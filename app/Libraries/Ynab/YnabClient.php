<?php

namespace App\Libraries\Ynab;

use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\CURLRequest;
use Config\Ynab as YnabConfig;
use Throwable;

/**
 * Thin wrapper around the YNAB REST API v1.
 *
 * Since API v1.78 "budgets" are called "plans": paths are /plans/{plan_id}/...
 * Amounts are always in milliunits (1 EUR = 1000).
 */
class YnabClient
{
    public function __construct(
        private readonly CURLRequest $http,
        private readonly YnabConfig $config,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->config->token !== '';
    }

    /**
     * @return list<array{id: string, name: string, last_modified_on: ?string}>
     */
    public function getPlans(): array
    {
        return $this->cached('ynab_plans', function (): array {
            $data = $this->request('GET', 'plans');

            return array_map(static fn (array $p): array => [
                'id'               => $p['id'],
                'name'             => $p['name'],
                'last_modified_on' => $p['last_modified_on'] ?? null,
            ], $data['plans'] ?? []);
        });
    }

    /**
     * Open and closed accounts, deleted ones excluded.
     *
     * @return list<array<string, mixed>>
     */
    public function getAccounts(string $planId): array
    {
        $this->assertId($planId);

        return $this->cached('ynab_accounts_v2_' . $planId, function () use ($planId): array {
            $data = $this->request('GET', "plans/{$planId}/accounts");

            $accounts = array_values(array_filter(
                $data['accounts'] ?? [],
                static fn (array $a): bool => empty($a['deleted']),
            ));

            return array_map(static fn (array $a): array => [
                'id'      => $a['id'],
                'name'    => $a['name'],
                'type'    => $a['type'] ?? null,
                'closed'  => (bool) ($a['closed'] ?? false),
                'balance' => (int) ($a['balance'] ?? 0),
                // payee to use for a transfer to this account
                'transfer_payee_id' => $a['transfer_payee_id'] ?? null,
            ], $accounts);
        });
    }

    /** Drops the cached accounts of a plan, e.g. after creating an account on YNAB. */
    public function forgetAccounts(string $planId): void
    {
        $this->assertId($planId);
        $this->cache?->delete('ynab_accounts_v2_' . $planId);
    }

    public function findAccount(string $planId, string $accountId): ?array
    {
        foreach ($this->getAccounts($planId) as $account) {
            if ($account['id'] === $accountId) {
                return $account;
            }
        }

        return null;
    }

    /**
     * Transactions of one account in [since, until] (dates Y-m-d). Never cached.
     *
     * @return list<array<string, mixed>>
     */
    public function getTransactions(string $planId, string $accountId, string $sinceDate, ?string $untilDate = null): array
    {
        $this->assertId($planId);
        $this->assertId($accountId);

        $query = ['since_date' => $sinceDate];
        if ($untilDate !== null) {
            $query['until_date'] = $untilDate;
        }

        $data = $this->request('GET', "plans/{$planId}/accounts/{$accountId}/transactions", ['query' => $query]);

        return $data['transactions'] ?? [];
    }

    /**
     * Transactions of every account of the plan from $sinceDate (Y-m-d). Never cached.
     *
     * @return list<array<string, mixed>>
     */
    public function getPlanTransactions(string $planId, string $sinceDate): array
    {
        $this->assertId($planId);

        $data = $this->request('GET', "plans/{$planId}/transactions", ['query' => ['since_date' => $sinceDate]]);

        return $data['transactions'] ?? [];
    }

    /**
     * Bulk create. Returns the API `data` object (transaction_ids, duplicate_import_ids, ...).
     *
     * @param list<array<string, mixed>> $transactions
     */
    public function createTransactions(string $planId, array $transactions): array
    {
        $this->assertId($planId);

        return $this->request('POST', "plans/{$planId}/transactions", [
            'json' => ['transactions' => array_values($transactions)],
        ]);
    }

    /**
     * Bulk partial update (PATCH): each item has `id` plus only the fields to change.
     * Returns the API `data` object (transaction_ids, transactions, ...).
     *
     * @param list<array<string, mixed>> $transactions
     */
    public function updateTransactions(string $planId, array $transactions): array
    {
        $this->assertId($planId);

        return $this->request('PATCH', "plans/{$planId}/transactions", [
            'json' => ['transactions' => array_values($transactions)],
        ]);
    }

    /**
     * Performs a request and returns the decoded `data` member.
     */
    private function request(string $method, string $path, array $options = []): array
    {
        if (! $this->isConfigured()) {
            throw new YnabException('Token YNAB non configurato: impostare ynab.token nel file .env');
        }

        $options += [
            'headers' => [],
        ];
        $options['headers'] += [
            'Authorization' => 'Bearer ' . $this->config->token,
            'Accept'        => 'application/json',
        ];
        $options['http_errors'] = false;
        $options['timeout']     = $this->config->timeout;

        $url = rtrim($this->config->baseUrl, '/') . '/' . $path;

        try {
            $response = $this->http->request($method, $url, $options);
        } catch (Throwable $e) {
            throw new YnabException('Impossibile contattare YNAB: ' . $e->getMessage(), 0);
        }

        $status = $response->getStatusCode();
        $body   = json_decode((string) $response->getBody(), true);

        if ($status >= 200 && $status < 300) {
            if (! is_array($body) || ! isset($body['data']) || ! is_array($body['data'])) {
                throw new YnabException('Risposta YNAB non valida', $status);
            }

            return $body['data'];
        }

        $error  = is_array($body) ? ($body['error'] ?? []) : [];
        $name   = $error['name'] ?? null;
        $detail = $error['detail'] ?? ('HTTP ' . $status);

        $message = match (true) {
            $status === 401 => 'Token YNAB non valido o revocato (401).',
            $status === 403 => 'Accesso negato da YNAB (403): ' . $detail,
            $status === 404 => 'Risorsa YNAB non trovata (404): ' . $detail,
            $status === 429 => 'Limite di 200 richieste/ora verso YNAB superato (429): riprovare più tardi.',
            default         => 'Errore YNAB (' . $status . '): ' . $detail,
        };

        throw new YnabException($message, $status, $name);
    }

    private function cached(string $key, callable $fn): array
    {
        if ($this->cache === null || $this->config->cacheTtl <= 0) {
            return $fn();
        }

        $hit = $this->cache->get($key);
        if (is_array($hit)) {
            return $hit;
        }

        $value = $fn();
        $this->cache->save($key, $value, $this->config->cacheTtl);

        return $value;
    }

    private function assertId(string $id): void
    {
        // YNAB ids are UUIDs; plan_id also accepts "last-used" / "default".
        if (! preg_match('/^(?:[0-9a-f-]{36}|last-used|default)$/i', $id)) {
            throw new YnabException('Identificativo YNAB non valido: ' . $id);
        }
    }
}
