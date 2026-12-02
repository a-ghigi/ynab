<?php

namespace App\Libraries\Splitwise;

use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\CURLRequest;
use Config\Splitwise as SplitwiseConfig;
use Throwable;

/**
 * Thin wrapper around the Splitwise REST API v3.0 (https://dev.splitwise.com/).
 * Amounts are decimal strings ("23.20"), dates ISO 8601 in UTC.
 */
class SplitwiseClient
{
    public function __construct(
        private readonly CURLRequest $http,
        private readonly SplitwiseConfig $config,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->config->apiKey !== '';
    }

    /**
     * @return array{id: int, first_name: string}
     */
    public function getCurrentUser(): array
    {
        return $this->cached('splitwise_me', function (): array {
            $user = $this->request('get_current_user')['user'] ?? null;
            if (! is_array($user) || ! isset($user['id'])) {
                throw new SplitwiseException('Risposta Splitwise non valida (utente corrente)');
            }

            return ['id' => (int) $user['id'], 'first_name' => (string) ($user['first_name'] ?? '')];
        });
    }

    /**
     * Real groups (the "non-group expenses" pseudo group 0 excluded).
     *
     * @return list<array{id: int, name: string, members: list<array{id: int, first_name: string}>}>
     */
    public function getGroups(): array
    {
        return $this->cached('splitwise_groups', function (): array {
            $groups = [];
            foreach ($this->request('get_groups')['groups'] ?? [] as $g) {
                if ((int) ($g['id'] ?? 0) === 0) {
                    continue;
                }
                $groups[] = [
                    'id'      => (int) $g['id'],
                    'name'    => (string) ($g['name'] ?? ''),
                    'members' => array_map(static fn (array $m): array => [
                        'id'         => (int) $m['id'],
                        'first_name' => (string) ($m['first_name'] ?? ''),
                    ], $g['members'] ?? []),
                ];
            }

            return $groups;
        });
    }

    /**
     * All the expenses (payments included) of a group created or changed after $updatedAfter (ISO 8601),
     * whatever their date. Deleted ones are included (with deleted_at). Never cached.
     *
     * @return list<array<string, mixed>>
     */
    public function getExpenses(int $groupId, string $updatedAfter): array
    {
        $size     = max(1, $this->config->pageSize);
        $expenses = [];
        for ($offset = 0; ; $offset += $size) {
            $page = $this->request('get_expenses', [
                'group_id'    => $groupId,
                'updated_after' => $updatedAfter,
                'limit'       => $size,
                'offset'      => $offset,
            ])['expenses'] ?? [];
            array_push($expenses, ...$page);
            if (count($page) < $size) {
                return $expenses;
            }
        }
    }

    /**
     * GET request; returns the decoded body.
     */
    private function request(string $path, array $query = []): array
    {
        if (! $this->isConfigured()) {
            throw new SplitwiseException('API key Splitwise non configurata: impostare splitwise.apiKey nel file .env');
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->config->apiKey,
                'Accept'        => 'application/json',
            ],
            'http_errors' => false,
            'timeout'     => $this->config->timeout,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }

        try {
            $response = $this->http->request('GET', rtrim($this->config->baseUrl, '/') . '/' . $path, $options);
        } catch (Throwable $e) {
            throw new SplitwiseException('Impossibile contattare Splitwise: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();
        $body   = json_decode((string) $response->getBody(), true);

        if ($status >= 200 && $status < 300) {
            if (! is_array($body)) {
                throw new SplitwiseException('Risposta Splitwise non valida', $status);
            }
            if (! empty($body['errors'])) {
                throw new SplitwiseException('Errore Splitwise: ' . self::errorText($body['errors']), $status);
            }

            return $body;
        }

        $detail = is_array($body) ? self::errorText($body['errors'] ?? $body['error'] ?? null) : '';
        $detail = $detail !== '' ? $detail : 'HTTP ' . $status;

        throw new SplitwiseException(match ($status) {
            401     => 'API key Splitwise non valida o revocata (401).',
            403     => 'Accesso negato da Splitwise (403): ' . $detail,
            404     => 'Risorsa Splitwise non trovata (404): ' . $detail,
            429     => 'Troppe richieste a Splitwise (429): riprovare più tardi.',
            default => 'Errore Splitwise (' . $status . '): ' . $detail,
        }, $status);
    }

    /** Splitwise errors come as a string, a list or {"base": [...]}. */
    private static function errorText(mixed $errors): string
    {
        if (is_string($errors)) {
            return $errors;
        }
        if (! is_array($errors)) {
            return '';
        }
        $flat = [];
        array_walk_recursive($errors, static function ($v) use (&$flat): void {
            $flat[] = (string) $v;
        });

        return implode(' ', $flat);
    }

    private function cached(string $key, callable $fn): array
    {
        if ($this->cache === null || $this->config->cacheTtl <= 0) {
            return $fn();
        }

        // the key depends on the API key: changing account must not show the old groups
        $key .= '_' . substr(sha1($this->config->apiKey), 0, 12);
        $hit = $this->cache->get($key);
        if (is_array($hit)) {
            return $hit;
        }

        $value = $fn();
        $this->cache->save($key, $value, $this->config->cacheTtl);

        return $value;
    }
}
