<?php

namespace Tests\Unit;

use App\Libraries\Ynab\YnabClient;
use App\Libraries\Ynab\YnabException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use Config\Ynab;

/**
 * @internal
 */
final class YnabClientTest extends CIUnitTestCase
{
    private const PLAN    = '11111111-1111-1111-1111-111111111111';
    private const ACCOUNT = '22222222-2222-2222-2222-222222222222';

    private MockCURLRequest $http;

    private function client(string $rawResponse, string $token = 'tok'): YnabClient
    {
        $this->http = new MockCURLRequest(new App(), new URI(), new Response(new App()));
        $this->http->setOutput($rawResponse);

        $config        = new Ynab();
        $config->token = $token;

        return new YnabClient($this->http, $config, null);
    }

    private static function http(int $status, array $body): string
    {
        return "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\n\r\n" . json_encode($body);
    }

    public function testGetTransactionsUsesPlansPathDatesAndBearerToken(): void
    {
        $client = $this->client(self::http(200, ['data' => ['transactions' => [['id' => 't1']], 'server_knowledge' => 1]]));

        $txs = $client->getTransactions(self::PLAN, self::ACCOUNT, '2026-11-01', '2026-11-30');

        $this->assertSame([['id' => 't1']], $txs);
        $this->assertSame(
            'https://api.ynab.com/v1/plans/' . self::PLAN . '/accounts/' . self::ACCOUNT . '/transactions?since_date=2026-11-01&until_date=2026-11-30',
            $this->http->curl_options[CURLOPT_URL],
        );
        $this->assertContains('Authorization: Bearer tok', $this->http->curl_options[CURLOPT_HTTPHEADER]);
    }

    public function testCreateTransactionsPostsBulkBody(): void
    {
        $client = $this->client(self::http(201, ['data' => ['transaction_ids' => ['a'], 'duplicate_import_ids' => ['CI4:x'], 'server_knowledge' => 2]]));

        $data = $client->createTransactions(self::PLAN, [['amount' => -1000]]);

        $this->assertSame(['CI4:x'], $data['duplicate_import_ids']);
        $this->assertSame('POST', $this->http->curl_options[CURLOPT_CUSTOMREQUEST]);
        $this->assertSame('{"transactions":[{"amount":-1000}]}', $this->http->curl_options[CURLOPT_POSTFIELDS]);
    }

    public function testGetPlanTransactionsReadsEveryAccount(): void
    {
        $client = $this->client(self::http(200, ['data' => ['transactions' => [['id' => 't1']], 'server_knowledge' => 1]]));

        $this->assertSame([['id' => 't1']], $client->getPlanTransactions(self::PLAN, '2026-11-01'));
        $this->assertSame('https://api.ynab.com/v1/plans/' . self::PLAN . '/transactions?since_date=2026-11-01', $this->http->curl_options[CURLOPT_URL]);
    }

    public function testForgetAccountsDropsThePlanCache(): void
    {
        $cache = $this->createMock(\CodeIgniter\Cache\CacheInterface::class);
        $cache->expects($this->once())->method('delete')->with('ynab_accounts_v2_' . self::PLAN);

        $http = new MockCURLRequest(new App(), new URI(), new Response(new App()));
        (new YnabClient($http, new Ynab(), $cache))->forgetAccounts(self::PLAN);
    }

    public function testAccountsExcludeDeleted(): void
    {
        $client = $this->client(self::http(200, ['data' => ['accounts' => [
            ['id' => 'a', 'name' => 'Conto', 'type' => 'checking', 'closed' => false, 'deleted' => false, 'balance' => 1000],
            ['id' => 'b', 'name' => 'Vecchio', 'deleted' => true],
        ]]]));

        $accounts = $client->getAccounts(self::PLAN);

        $this->assertSame(['a'], array_column($accounts, 'id'));
    }

    public function testRateLimitError(): void
    {
        $client = $this->client(self::http(429, ['error' => ['id' => '429', 'name' => 'too_many_requests', 'detail' => 'Too many']]));

        try {
            $client->getPlans();
            $this->fail('exception expected');
        } catch (YnabException $e) {
            $this->assertSame(429, $e->getHttpStatus());
            $this->assertSame('too_many_requests', $e->getErrorName());
        }
    }

    public function testMissingTokenAndInvalidIds(): void
    {
        $this->expectException(YnabException::class);
        $this->client('', '')->getPlans();
    }

    public function testInvalidIdIsRejectedBeforeRequest(): void
    {
        $this->expectException(YnabException::class);
        $this->client(self::http(200, ['data' => []]))->getAccounts('../../etc');
    }
}
