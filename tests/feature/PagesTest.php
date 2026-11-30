<?php

namespace Tests\Feature;

use App\Libraries\Import\StatementParser;
use App\Libraries\Ynab\YnabClient;
use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Renders the HTML pages and API endpoints with mocked models/YNAB (no DB, no network).
 *
 * @internal
 */
final class PagesTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const PLAN = '11111111-1111-1111-1111-111111111111';

    private array $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->profile = ['id' => 1, 'name' => 'Banca <Test>', 'skip_rows' => 3, 'col_date' => 'Data contabile', 'col_amount' => 'Importo', 'col_payee' => 'Descrizione', 'default_plan_id' => self::PLAN] + ImportProfileModel::defaults();

        $profiles = $this->getMockBuilder(ImportProfileModel::class)->disableOriginalConstructor()->onlyMethods(['find', 'listByName'])->getMock();
        $profiles->method('listByName')->willReturn([$this->profile]);
        $profiles->method('find')->willReturnCallback(fn ($id) => $id === 1 ? $this->profile : null);
        Factories::injectMock('models', ImportProfileModel::class, $profiles);

        $runs = $this->getMockBuilder(ImportRunModel::class)->disableOriginalConstructor()->onlyMethods(['find', 'listRecent'])->getMock();
        $runs->method('find')->willReturnCallback(fn ($id) => $id === 9 ? $this->sampleRun() : null);
        $runs->method('listRecent')->willReturn([[
            'id' => 9, 'filename' => 'conto.csv', 'account_name' => 'Conto', 'date_from' => '2026-11-03', 'date_to' => '2026-11-28',
            'status' => 'analyzed', 'created_count' => 0, 'created_at' => '2026-11-29 10:00:00', 'profile_name' => 'Banca',
        ]]);
        Factories::injectMock('models', ImportRunModel::class, $runs);

        $ynab = $this->createMock(YnabClient::class);
        $ynab->method('getPlans')->willReturn([['id' => self::PLAN, 'name' => 'Casa', 'last_modified_on' => null]]);
        $ynab->method('getAccounts')->willReturn([['id' => 'a', 'name' => 'Conto', 'type' => 'checking', 'closed' => false, 'balance' => 0]]);
        Services::injectMock('ynab', $ynab);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Factories::reset('models');
        Services::reset();
    }

    private function sampleRun(): array
    {
        $row = static fn (int $i, string $d, int $a, string $p) => ['index' => $i, 'line' => $i + 5, 'date' => $d, 'amount_milli' => $a, 'payee' => $p, 'memo' => '', 'import_id' => 'CI4:x' . $i];
        $tx  = static fn (string $id, string $d, int $a) => ['id' => $id, 'date' => $d, 'amount' => $a, 'payee_name' => 'Payee ' . $id, 'memo' => null, 'cleared' => 'cleared', 'approved' => true, 'import_id' => null, 'is_transfer' => false];

        return [
            'id' => 9, 'profile_id' => 1, 'plan_id' => self::PLAN, 'account_id' => 'a', 'account_name' => 'Conto', 'holding_account_id' => 'sw', 'holding_account_name' => 'Splitwise',
            'filename' => 'conto.csv', 'date_from' => '2026-11-03', 'date_to' => '2026-11-28', 'tolerance_days' => 3,
            'status' => 'analyzed', 'created_count' => 0, 'rows_json' => [],
            'result_json' => [
                'matched'   => [
                    ['row' => ['check_date' => '2026-11-01'] + $row(0, '2026-11-03', -45300, 'ESSELUNGA'), 'ynab' => $tx('t1', '2026-11-04', -45300), 'date_diff' => 1, 'method' => 'amount_date'],
                    ['row' => $row(4, '2026-11-02', -800, 'BAR'), 'ynab' => ['cleared' => 'uncleared'] + $tx('t3', '2026-11-02', -800), 'date_diff' => 0, 'method' => 'amount_date'],
                    ['row' => $row(5, '2026-11-01', -300, 'EDICOLA'), 'ynab' => ['approved' => false] + $tx('t4', '2026-11-01', -300), 'date_diff' => 0, 'method' => 'amount_date'],
                ],
                'to_move'   => [['row' => $row(3, '2026-11-08', -2500, 'PIZZERIA DA MARIO'), 'ynab' => ['flag_color' => 'red'] + $tx('sw1', '2026-11-09', -2500), 'date_diff' => 1]],
                'missing'   => [
                    ['row' => ['check_date' => '2026-11-07'] + $row(1, '2026-11-05', 1250000, 'BONIFICO <script>'), 'insertable' => true, 'reason' => null],
                    ['row' => $row(2, '2026-12-05', -100, 'FUTURO'), 'insertable' => false, 'reason' => 'Data futura'],
                ],
                'ynab_only' => [$tx('t2', '2026-11-15', -9990)],
                'warnings'  => ['Riga 9 ignorata: data mancante'],
                'refreshed_at' => '2026-11-29 18:30:00',
                'commits'   => [['created' => 1, 'transaction_ids' => ['c1'], 'duplicate_import_ids' => [], 'skipped' => [], 'moved' => 0, 'moved_ids' => [], 'move_failed_ids' => [], 'committed_at' => '2026-11-28 09:00:00']],
                'summary'   => ['rows' => 6, 'matched' => 3, 'to_move' => 1, 'missing' => 2, 'ynab_only' => 1],
            ],
        ];
    }

    public function testImportForm(): void
    {
        $r = $this->get('import');
        $r->assertOK();
        $r->assertSee('Banca &lt;Test&gt;');
        $r->assertSee('Casa');
        $r->assertSee('name="csrf_test_name"');
    }

    public function testReportPageEscapesAndShowsSections(): void
    {
        $r = $this->get('import/9');
        $r->assertOK();
        $r->assertSee('BONIFICO &lt;script&gt;');
        $r->assertDontSee('BONIFICO <script>');
        $r->assertSee('1.250,00');
        $r->assertSee('-45,30');
        $r->assertSee('-9,99');
        $r->assertSee('name="rows[]" value="1"');
        $r->assertDontSee('name="rows[]" value="2"');
        $r->assertSee('Payee t2');
        $r->assertSee('Da spostare da Splitwise');
        $r->assertSee('PIZZERIA DA MARIO');
        $r->assertSee('name="move[]" value="3"');
        $r->assertSee('Conferma su YNAB i selezionati');
        $r->assertSee('ctrl 07/11/2026');
        $r->assertSee('<th>Data valuta</th><th>Data YNAB</th>');   // already on YNAB section
        $r->assertSee('Data op. 01/11/2026');
        $r->assertSee('Ricontrolla su YNAB');
        $r->assertSee('import/9/refresh');
        $r->assertSee('ultimo controllo: 29/11/2026 18:30');
        $r->assertSee('Conferma del 2026-11-28 09:00:00');
        // only uncleared or unapproved matched transactions are selectable, through the commit form
        $r->assertSee('2 da marcare cleared e approvare');
        $r->assertSee('name="clear[]" value="5"');
        $r->assertSee('form="commit-form" name="clear[]" value="4"');
        $r->assertDontSee('name="clear[]" value="0"');
    }

    public function testUnknownRunIs404(): void
    {
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->get('import/12345');
    }

    public function testProfilesPages(): void
    {
        $this->get('profiles')->assertSee('Banca &lt;Test&gt;');
        $this->get('profiles/new')->assertOK();
        $r = $this->get('profiles/1/edit');
        $r->assertOK();
        $r->assertSee('Prova il profilo su un file');
    }

    public function testRunsPage(): void
    {
        $this->get('runs')->assertSee('conto.csv');
    }

    public function testApiPlansAndAccounts(): void
    {
        $this->get('api/plans')->assertJSONFragment(['plans' => [['id' => self::PLAN, 'name' => 'Casa', 'last_modified_on' => null]]]);
        $accounts = json_decode($this->get('api/plans/' . self::PLAN . '/accounts')->getJSON(), true)['accounts'];
        $this->assertSame('Conto', $accounts[0]['name']);
    }

    public function testApiShowRunFlattensResult(): void
    {
        $json = json_decode($this->get('api/import/9')->getJSON(), true);
        $this->assertSame(9, $json['run']['id']);
        $this->assertSame(2, $json['run']['summary']['missing']);
        $this->assertArrayNotHasKey('rows_json', $json['run']);
    }

    public function testApiPostRequiresCustomHeader(): void
    {
        $this->withBodyFormat('json')->post('api/import/9/commit', ['rows' => [1]])->assertStatus(403);
    }

    public function testApiRefreshRequiresCustomHeader(): void
    {
        $this->post('api/import/9/refresh')->assertStatus(403);
    }

    public function testHtmlPostRequiresCsrfToken(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->post('import/9/commit', ['rows' => [1]]);
    }
}
