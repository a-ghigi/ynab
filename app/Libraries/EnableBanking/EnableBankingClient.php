<?php

namespace App\Libraries\EnableBanking;

use CodeIgniter\Cache\CacheInterface;
use CodeIgniter\HTTP\CURLRequest;
use Config\EnableBanking as EnableBankingConfig;
use DateTimeImmutable;
use Throwable;

/**
 * Thin wrapper around the Enable Banking API (https://enablebanking.com/docs/api/reference/).
 * Every request is authenticated with a JWT signed (RS256) with the application's private key.
 */
class EnableBankingClient
{
    /** PSU headers of the user who started the request, if present. */
    private array $psuHeaders = [];

    public function __construct(
        private readonly CURLRequest $http,
        private readonly EnableBankingConfig $config,
        private readonly ?CacheInterface $cache = null,
    ) {
    }

    /**
     * Data of the user who is using the app right now (the real IP address and browser of
     * their request). With them the bank treats the access as made by the user, which is not
     * subject to the daily limit of unattended accesses (PSD2: usually 4 a day per account).
     * A local address (the app opened on localhost or from the home network) is replaced by the
     * public one: some banks (ING) require a valid Psu-Ip-Address and fail with an internal error.
     */
    public function setPsu(string $ipAddress, string $userAgent): void
    {
        if ($ipAddress !== '' && ! self::isPublicIp($ipAddress)) {
            $ipAddress = $this->publicIp() ?? $ipAddress;
        }

        $this->psuHeaders = array_filter([
            'Psu-Ip-Address' => $ipAddress,
            'Psu-User-Agent' => mb_substr($userAgent, 0, 500),
        ], static fn (string $v) => $v !== '');
    }

    /** Public IP address of this connection, from config publicIpUrl (cached); null if unknown. */
    public function publicIp(): ?string
    {
        if ($this->config->publicIpUrl === '') {
            return null;
        }
        $key = 'enablebanking_public_ip';
        $ip  = $this->cache?->get($key);
        if (is_string($ip) && self::isPublicIp($ip)) {
            return $ip;
        }

        try {
            $response = $this->http->request('GET', $this->config->publicIpUrl, ['http_errors' => false, 'timeout' => 5]);
            $ip       = trim((string) $response->getBody());
        } catch (Throwable) {
            return null;
        }
        if ($response->getStatusCode() !== 200 || ! self::isPublicIp($ip)) {
            return null;
        }
        $this->cache?->save($key, $ip, 600);

        return $ip;
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public function isConfigured(): bool
    {
        return $this->config->appId !== '' && is_file($this->config->keyPath());
    }

    /**
     * Banks available in the configured country.
     *
     * @return list<array{name: string, country: string, maximum_consent_validity: ?int}>
     */
    public function getAspsps(): array
    {
        $key = 'enablebanking_aspsps_' . $this->config->country . '_' . $this->config->psuType;
        if ($this->cache !== null && $this->config->cacheTtl > 0 && is_array($hit = $this->cache->get($key))) {
            return $hit;
        }

        $banks = [];
        foreach ($this->request('GET', '/aspsps', ['country' => $this->config->country, 'psu_type' => $this->config->psuType])['aspsps'] ?? [] as $a) {
            $banks[] = [
                'name'                     => (string) ($a['name'] ?? ''),
                'country'                  => (string) ($a['country'] ?? $this->config->country),
                'maximum_consent_validity' => isset($a['maximum_consent_validity']) ? (int) $a['maximum_consent_validity'] : null,
            ];
        }
        usort($banks, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        if ($this->cache !== null && $this->config->cacheTtl > 0) {
            $this->cache->save($key, $banks, $this->config->cacheTtl);
        }

        return $banks;
    }

    /**
     * Starts the authorization at a bank.
     *
     * @param int|null $maxValidity bank's maximum consent validity, in seconds
     *
     * @return string URL the user must open to authorize the access
     */
    public function startAuth(string $bankName, string $state, ?int $maxValidity = null): string
    {
        $seconds = $this->config->validDays * 86400;
        if ($maxValidity !== null && $maxValidity > 0) {
            $seconds = min($seconds, $maxValidity);
        }

        $body = $this->request('POST', '/auth', [], [
            'access'       => ['valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + $seconds - 60)],
            'aspsp'        => ['name' => $bankName, 'country' => $this->config->country],
            'state'        => $state,
            'redirect_url' => $this->config->redirect(),
            'psu_type'     => $this->config->psuType,
        ]);
        if (! isset($body['url']) || ! is_string($body['url'])) {
            throw new EnableBankingException('Risposta Enable Banking non valida (URL di autorizzazione mancante)');
        }

        return $body['url'];
    }

    /**
     * Exchanges the `code` of the redirect with a session (accounts included).
     */
    public function createSession(string $code): array
    {
        $session = $this->request('POST', '/sessions', [], ['code' => $code]);
        if (! isset($session['session_id']) || ! is_array($session['accounts'] ?? null)) {
            throw new EnableBankingException('Risposta Enable Banking non valida (sessione)');
        }

        return $session;
    }

    /**
     * All the transactions of an account in the period (every page). Never cached.
     *
     * @return list<array<string, mixed>>
     */
    public function getTransactions(string $accountUid, string $dateFrom, ?string $dateTo = null): array
    {
        $transactions = [];
        $key          = null;
        $seen         = [];
        do {
            $query = array_filter([
                'date_from'        => $dateFrom,
                'date_to'          => $dateTo,
                'continuation_key' => $key,
            ], static fn ($v) => $v !== null && $v !== '');

            $page = $this->request('GET', '/accounts/' . rawurlencode($accountUid) . '/transactions', $query);
            array_push($transactions, ...($page['transactions'] ?? []));

            $key = $page['continuation_key'] ?? null;
            if ($key !== null && isset($seen[$key])) {
                throw new EnableBankingException('Paginazione Enable Banking in loop (continuation_key ripetuta)');
            }
            $seen[(string) $key] = true;
        } while ($key !== null && $key !== '');

        return $transactions;
    }

    /**
     * Same as getTransactions(), one request per calendar month. Fineco answers for a card only the
     * transactions of the month of date_from, whatever date_to is: the period is read month by month.
     * A transaction returned twice (same entry_reference) is kept once.
     */
    public function getTransactionsByMonth(string $accountUid, string $dateFrom, ?string $dateTo = null): array
    {
        $transactions = [];
        $seen         = [];
        foreach (self::months($dateFrom, $dateTo ?? date('Y-m-d')) as [$from, $to]) {
            foreach ($this->getTransactions($accountUid, $from, $to) as $t) {
                $key = (string) ($t['entry_reference'] ?? $t['transaction_id'] ?? '');
                if ($key !== '') {
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $transactions[] = $t;
            }
        }

        return $transactions;
    }

    /**
     * Calendar months covering [from, to], each cut to the period: [[from, to], ...] (Y-m-d).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function months(string $from, string $to): array
    {
        $months = [];
        $start  = new DateTimeImmutable($from);
        $end    = new DateTimeImmutable($to);
        while ($start <= $end) {
            $monthEnd = $start->modify('last day of this month');
            $months[] = [$start->format('Y-m-d'), min($monthEnd, $end)->format('Y-m-d')];
            $start    = $monthEnd->modify('+1 day');
        }

        return $months;
    }

    /**
     * JWT for the Authorization header: RS256, kid = application ID, valid for one hour.
     */
    public function jwt(?int $now = null): string
    {
        $now     = $now ?? time();
        $header  = ['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $this->config->appId];
        $payload = [
            'iss' => 'enablebanking.com',
            'aud' => 'api.enablebanking.com',
            'iat' => $now,
            'exp' => $now + 3600,
        ];
        $input = self::b64u(json_encode($header)) . '.' . self::b64u(json_encode($payload));

        $pem = @file_get_contents($this->config->keyPath());
        $key = $pem !== false ? openssl_pkey_get_private($pem) : false;
        if ($key === false || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new EnableBankingException('Impossibile firmare il JWT: controllare enablebanking.keyFile (chiave privata .pem)');
        }

        return $input . '.' . self::b64u($signature);
    }

    private static function b64u(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function request(string $method, string $path, array $query = [], ?array $json = null): array
    {
        if ($this->config->appId === '') {
            throw new EnableBankingException('Enable Banking non configurato: impostare enablebanking.appId nel file .env');
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->jwt(),
                'Accept'        => 'application/json',
            ] + $this->psuHeaders,
            'http_errors' => false,
            'timeout'     => $this->config->timeout,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->http->request($method, rtrim($this->config->baseUrl, '/') . $path, $options);
        } catch (Throwable $e) {
            throw new EnableBankingException('Impossibile contattare Enable Banking: ' . $e->getMessage());
        }

        $status = $response->getStatusCode();
        $body   = json_decode((string) $response->getBody(), true);

        if ($status >= 200 && $status < 300) {
            if (! is_array($body)) {
                throw new EnableBankingException('Risposta Enable Banking non valida', $status);
            }

            return $body;
        }

        $detail = is_array($body) ? trim(($body['message'] ?? '') . ' ' . (is_string($body['detail'] ?? null) ? $body['detail'] : json_encode($body['detail'] ?? ''))) : '';
        $detail = trim($detail, ' "') !== '' ? trim($detail, ' "') : 'HTTP ' . $status;

        // the bank itself failed (e.g. ING "Internal server error"), Enable Banking only passes it on
        if (is_array($body) && ($body['error'] ?? null) === 'ASPSP_ERROR') {
            $bankMessage = is_array($body['detail'] ?? null) ? trim((string) ($body['detail']['message'] ?? '')) : '';

            throw new EnableBankingException(
                'La banca ha risposto con un errore' . ($bankMessage !== '' ? " ({$bankMessage})" : '')
                . ': di solito è un disservizio temporaneo, riprovare più tardi. Se continua, ricollegare la banca dalla pagina Banche.',
                $status,
            );
        }

        throw new EnableBankingException(match ($status) {
            401     => 'Enable Banking ha rifiutato le credenziali (401): controllare appId e chiave privata. ' . $detail,
            403     => 'Accesso negato da Enable Banking (403): il consenso potrebbe essere scaduto o revocato, ricollegare la banca. ' . $detail,
            404     => 'Risorsa Enable Banking non trovata (404): ' . $detail,
            422     => 'Richiesta rifiutata da Enable Banking (422): ' . $detail,
            429     => 'Troppe letture del conto (429): la banca concede poche letture al giorno (di norma 4 per conto) quando non risulti presente. Riprovare domani. ' . $detail,
            default => 'Errore Enable Banking (' . $status . '): ' . $detail,
        }, $status);
    }
}
