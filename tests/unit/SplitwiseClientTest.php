<?php

namespace Tests\Unit;

use App\Libraries\Splitwise\SplitwiseClient;
use App\Libraries\Splitwise\SplitwiseException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use Config\Splitwise;

/**
 * @internal
 */
final class SplitwiseClientTest extends CIUnitTestCase
{
    private MockCURLRequest $http;

    private function client(string $rawResponse, string $key = 'key'): SplitwiseClient
    {
        $this->http = new MockCURLRequest(new App(), new URI(), new Response(new App()));
        $this->http->setOutput($rawResponse);

        $config         = new Splitwise();
        $config->apiKey = $key;

        return new SplitwiseClient($this->http, $config, null);
    }

    private static function http(int $status, array $body): string
    {
        return "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\n\r\n" . json_encode($body);
    }

    public function testGetExpensesUsesGroupDateAndBearer(): void
    {
        $client = $this->client(self::http(200, ['expenses' => [['id' => 1]]]));

        $this->assertSame([['id' => 1]], $client->getExpenses(42, '2026-11-01T00:00:00+01:00'));
        $this->assertSame(
            'https://secure.splitwise.com/api/v3.0/get_expenses?group_id=42&updated_after=2026-11-01T00%3A00%3A00%2B01%3A00&limit=100&offset=0',
            $this->http->curl_options[CURLOPT_URL],
        );
        $this->assertContains('Authorization: Bearer key', $this->http->curl_options[CURLOPT_HTTPHEADER]);
    }

    public function testGetGroupsSkipsNonGroupExpenses(): void
    {
        $client = $this->client(self::http(200, ['groups' => [
            ['id' => 0, 'name' => 'Non-group expenses', 'members' => []],
            ['id' => 7, 'name' => 'Casa', 'members' => [['id' => 1, 'first_name' => 'Angelo', 'last_name' => 'X']]],
        ]]));

        $this->assertSame([['id' => 7, 'name' => 'Casa', 'members' => [['id' => 1, 'first_name' => 'Angelo']]]], $client->getGroups());
    }

    public function testUnauthorized(): void
    {
        $client = $this->client(self::http(401, ['error' => 'Invalid API request: you are not logged in']));

        $this->expectException(SplitwiseException::class);
        $this->expectExceptionMessage('API key Splitwise non valida');
        $client->getCurrentUser();
    }

    public function testMissingApiKey(): void
    {
        $this->expectException(SplitwiseException::class);
        $this->client('', '')->getGroups();
    }
}
