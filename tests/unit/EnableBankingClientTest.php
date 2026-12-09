<?php

namespace Tests\Unit;

use App\Libraries\EnableBanking\EnableBankingClient;
use App\Libraries\EnableBanking\EnableBankingException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use Config\EnableBanking;

/**
 * @internal
 */
final class EnableBankingClientTest extends CIUnitTestCase
{
    private static string $keyFile;
    private static string $publicKey;

    /** Requests made, one per response. */
    private array $sent = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $key             = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::$keyFile   = tempnam(sys_get_temp_dir(), 'eb') . '.pem';
        openssl_pkey_export_to_file($key, self::$keyFile);
        self::$publicKey = openssl_pkey_get_details($key)['key'];
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$keyFile);
        parent::tearDownAfterClass();
    }

    /**
     * @param list<string> $responses raw HTTP responses, returned in order
     */
    private function client(array $responses, string $keyFile = ''): EnableBankingClient
    {
        $sent = &$this->sent;
        $http = new class ($responses, $sent) extends MockCURLRequest {
            public function __construct(private array $queue, private array &$sent)
            {
                parent::__construct(new App(), new URI(), new Response(new App()));
            }

            protected function sendRequest(array $curlOptions = []): string
            {
                $this->sent[] = $curlOptions;

                return array_shift($this->queue) ?? '';
            }
        };

        $config          = new EnableBanking();
        $config->appId   = 'app-id';
        $config->keyFile = $keyFile !== '' ? $keyFile : self::$keyFile;
        $config->redirectUrl = 'https://localhost:8080/banks/callback';

        return new EnableBankingClient($http, $config, null);
    }

    private static function http(int $status, array $body): string
    {
        return "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\n\r\n" . json_encode($body);
    }

    private static function b64d(string $s): string
    {
        return base64_decode(strtr($s, '-_', '+/'), true);
    }

    public function testJwtIsSignedWithTheApplicationKey(): void
    {
        $jwt = $this->client([])->jwt(1_000_000);
        [$h, $p, $sig] = explode('.', $jwt);

        $this->assertSame(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'app-id'], json_decode(self::b64d($h), true));
        $this->assertSame(['iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => 1_000_000, 'exp' => 1_003_600], json_decode(self::b64d($p), true));
        $this->assertSame(1, openssl_verify($h . '.' . $p, self::b64d($sig), self::$publicKey, OPENSSL_ALGO_SHA256));
    }

    public function testMissingKeyIsReported(): void
    {
        $client = $this->client([], '/nonexistent/key.pem');
        $this->assertFalse($client->isConfigured());
        $this->expectException(EnableBankingException::class);
        $client->jwt();
    }

    public function testGetTransactionsFollowsContinuationKey(): void
    {
        $client = $this->client([
            self::http(200, ['transactions' => [['entry_reference' => 'a']], 'continuation_key' => 'k1']),
            self::http(200, ['transactions' => [['entry_reference' => 'b']], 'continuation_key' => null]),
        ]);

        $txs = $client->getTransactions('uid-1', '2026-09-01', '2026-11-30');

        $this->assertSame(['a', 'b'], array_column($txs, 'entry_reference'));
        $this->assertCount(2, $this->sent);
        $this->assertSame('https://api.enablebanking.com/accounts/uid-1/transactions?date_from=2026-09-01&date_to=2026-11-30', $this->sent[0][CURLOPT_URL]);
        $this->assertStringEndsWith('&continuation_key=k1', $this->sent[1][CURLOPT_URL]);
        $this->assertNotEmpty(preg_grep('/^Authorization: Bearer [\w-]+\.[\w-]+\.[\w-]+$/', $this->sent[0][CURLOPT_HTTPHEADER]));
    }

    public function testMonthsCoverThePeriod(): void
    {
        $this->assertSame([
            ['2026-10-10', '2026-10-31'],
            ['2026-11-01', '2026-11-30'],
            ['2026-12-01', '2026-12-09'],
        ], EnableBankingClient::months('2026-10-10', '2026-12-09'));
        $this->assertSame([['2026-12-01', '2026-12-09']], EnableBankingClient::months('2026-12-01', '2026-12-09'));
        $this->assertSame([], EnableBankingClient::months('2026-12-10', '2026-12-09'));
    }

    public function testTransactionsByMonthReadEveryMonthOnce(): void
    {
        $client = $this->client([
            self::http(200, ['transactions' => [['entry_reference' => 'oct']], 'continuation_key' => null]),
            self::http(200, ['transactions' => [['entry_reference' => 'nov'], ['entry_reference' => 'oct']], 'continuation_key' => null]),
        ]);

        $txs = $client->getTransactionsByMonth('uid-1', '2026-10-15', '2026-11-20');

        $this->assertSame(['oct', 'nov'], array_column($txs, 'entry_reference'));
        $this->assertStringEndsWith('?date_from=2026-10-15&date_to=2026-10-31', $this->sent[0][CURLOPT_URL]);
        $this->assertStringEndsWith('?date_from=2026-11-01&date_to=2026-11-20', $this->sent[1][CURLOPT_URL]);
    }

    public function testPsuHeadersAreSentWhenTheUserIsPresent(): void
    {
        $client = $this->client([self::http(200, ['transactions' => []]), self::http(200, ['transactions' => []])]);
        $client->getTransactions('uid-1', '2026-09-01');
        $this->assertEmpty(preg_grep('/^Psu-/', $this->sent[0][CURLOPT_HTTPHEADER]));

        $client->setPsu('192.0.2.10', 'Mozilla/5.0');
        $client->getTransactions('uid-1', '2026-09-01');
        $this->assertContains('Psu-Ip-Address: 192.0.2.10', $this->sent[1][CURLOPT_HTTPHEADER]);
        $this->assertContains('Psu-User-Agent: Mozilla/5.0', $this->sent[1][CURLOPT_HTTPHEADER]);
    }

    public function testLocalPsuAddressIsReplacedByThePublicOne(): void
    {
        $client = $this->client(["HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\n83.136.105.42", self::http(200, ['transactions' => []])]);

        $client->setPsu('127.0.0.1', 'Mozilla/5.0');
        $this->assertSame('https://api.ipify.org', $this->sent[0][CURLOPT_URL]);

        $client->getTransactions('uid-1', '2026-09-01');
        $this->assertContains('Psu-Ip-Address: 83.136.105.42', $this->sent[1][CURLOPT_HTTPHEADER]);
    }

    public function testLocalPsuAddressIsKeptWhenThePublicOneIsUnknown(): void
    {
        $client = $this->client(["HTTP/1.1 500 X\r\n\r\n", self::http(200, ['transactions' => []])]);

        $client->setPsu('192.168.1.5', 'Mozilla/5.0');
        $client->getTransactions('uid-1', '2026-09-01');

        $this->assertContains('Psu-Ip-Address: 192.168.1.5', $this->sent[1][CURLOPT_HTTPHEADER]);
    }

    public function testStartAuthSendsBankAndRedirect(): void
    {
        $client = $this->client([self::http(200, ['url' => 'https://bank.example/auth', 'authorization_id' => 'x'])]);

        $this->assertSame('https://bank.example/auth', $client->startAuth('Credit Agricole Cariparma', 'st', 86400));

        $body = json_decode($this->sent[0][CURLOPT_POSTFIELDS], true);
        $this->assertSame(['name' => 'Credit Agricole Cariparma', 'country' => 'IT'], $body['aspsp']);
        $this->assertSame('st', $body['state']);
        $this->assertSame('https://localhost:8080/banks/callback', $body['redirect_url']);
        // capped by the bank's maximum consent validity (1 day)
        $this->assertLessThanOrEqual(time() + 86400, strtotime($body['access']['valid_until']));
    }

    public function testExpiredConsentIsExplained(): void
    {
        $client = $this->client([self::http(403, ['message' => 'Session expired'])]);

        try {
            $client->getTransactions('uid-1', '2026-09-01');
            $this->fail('exception expected');
        } catch (EnableBankingException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertStringContainsString('ricollegare la banca', $e->getMessage());
            $this->assertStringContainsString('Session expired', $e->getMessage());
        }
    }

    public function testBankErrorIsExplained(): void
    {
        $client = $this->client([self::http(400, [
            'code'    => 400,
            'message' => 'Error interacting with ASPSP',
            'detail'  => ['message' => 'Internal server error', 'error_name' => 'HttpException', 'error_data' => []],
            'error'   => 'ASPSP_ERROR',
        ])]);

        try {
            $client->getTransactions('uid-1', '2026-11-01');
            $this->fail('exception expected');
        } catch (EnableBankingException $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertSame(
                'La banca ha risposto con un errore (Internal server error): di solito è un disservizio temporaneo, riprovare più tardi. Se continua, ricollegare la banca dalla pagina Banche.',
                $e->getMessage(),
            );
        }
    }
}
