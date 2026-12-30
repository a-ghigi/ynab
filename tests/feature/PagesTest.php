<?php

namespace Tests\Feature;

use App\Libraries\Auth\AuthService;
use App\Libraries\EnableBanking\EnableBankingClient;
use App\Libraries\Import\StatementParser;
use App\Libraries\Ynab\YnabClient;
use App\Models\BankAccountModel;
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

        $profiles = $this->getMockBuilder(ImportProfileModel::class)->disableOriginalConstructor()->onlyMethods(['find', 'listOrdered'])->getMock();
        $profiles->method('listOrdered')->willReturn([$this->profile, ['id' => 2, 'name' => 'Vecchia banca', 'hidden' => true] + ImportProfileModel::defaults()]);
        $profiles->method('find')->willReturnCallback(fn ($id) => $id === 1 ? $this->profile : null);
        Factories::injectMock('models', ImportProfileModel::class, $profiles);

        $runs = $this->getMockBuilder(ImportRunModel::class)->disableOriginalConstructor()->onlyMethods(['find', 'listRecent', 'lastCreatedAt'])->getMock();
        $runs->method('lastCreatedAt')->willReturn('2026-11-25');
        $runs->method('find')->willReturnCallback(fn ($id) => match ($id) { 9 => $this->sampleRun(), 10 => $this->splitwiseRun(), 11 => ['id' => 11, 'source' => ImportRunModel::SOURCE_BANK, 'profile_id' => null, 'bank_account_id' => 3] + $this->sampleRun(), default => null });
        $runs->method('listRecent')->willReturn([[
            'id' => 9, 'filename' => 'conto.csv', 'account_name' => 'Conto', 'date_from' => '2026-11-03', 'date_to' => '2026-11-28',
            'status' => 'analyzed', 'created_count' => 0, 'created_at' => '2026-11-29 10:00:00', 'profile_name' => 'Banca',
        ]]);
        Factories::injectMock('models', ImportRunModel::class, $runs);

        $banks = $this->getMockBuilder(BankAccountModel::class)->disableOriginalConstructor()->onlyMethods(['listWithSession'])->getMock();
        $banks->method('listWithSession')->willReturn([[
            'id' => 3, 'bank_session_id' => 1, 'uid' => 'u-1', 'iban' => 'IT00X0000000000000000001234', 'name' => 'ROSSI MARIO', 'details' => 'Conto <010>',
            'currency' => 'EUR', 'default_plan_id' => self::PLAN, 'default_account_id' => 'a', 'default_holding_account_id' => null,
            'aspsp_name' => 'Credit Agricole Cariparma', 'valid_until' => date('Y-m-d H:i:s', strtotime('+3 days')), 'hidden' => '0',
        ], [
            'id' => 4, 'bank_session_id' => 1, 'uid' => 'u-2', 'iban' => null, 'name' => 'Vecchia carta', 'details' => null,
            'currency' => 'EUR', 'default_plan_id' => null, 'default_account_id' => null, 'default_holding_account_id' => null,
            'aspsp_name' => 'Banca Sella', 'valid_until' => date('Y-m-d H:i:s', strtotime('+30 days')), 'hidden' => '1',
        ]]);
        Factories::injectMock('models', BankAccountModel::class, $banks);

        $ynab = $this->createMock(YnabClient::class);
        $ynab->method('getPlans')->willReturn([['id' => self::PLAN, 'name' => 'Casa', 'last_modified_on' => null]]);
        $ynab->method('getAccounts')->willReturn([['id' => 'a', 'name' => 'Conto', 'type' => 'checking', 'closed' => false, 'balance' => 0]]);
        Services::injectMock('ynab', $ynab);

        // signed in: the login itself is tested in AuthPagesTest
        $auth = $this->createMock(AuthService::class);
        $auth->method('user')->willReturn(['id' => 1, 'email' => 'me@example.com']);
        Services::injectMock('auth', $auth);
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
                'ynab_only' => [$tx('t2', '2026-11-15', -9990), ['cleared' => 'reconciled'] + $tx('t5', '2026-11-10', -1500)],
                'warnings'  => ['Riga 9 ignorata: data mancante'],
                'refreshed_at' => '2026-11-29 18:30:00',
                'commits'   => [['created' => 1, 'transaction_ids' => ['c1'], 'duplicate_import_ids' => [], 'skipped' => [], 'moved' => 0, 'moved_ids' => [], 'move_failed_ids' => [], 'committed_at' => '2026-11-28 09:00:00']],
                'summary'   => ['rows' => 6, 'matched' => 3, 'to_move' => 1, 'missing' => 2, 'ynab_only' => 2],
            ],
        ];
    }

    private function splitwiseRun(): array
    {
        $memo = 'Splitwise (4810) - Angelo,Michela - Pagato: 23.2,0.0 - Dovuto: 13.7,9.5';

        return [
            'id' => 10, 'source' => 'splitwise', 'profile_id' => null, 'plan_id' => self::PLAN, 'account_id' => 'a', 'account_name' => 'Conto',
            'holding_account_id' => 'sw', 'holding_account_name' => 'Splitwise', 'filename' => 'Splitwise: Casa',
            'date_from' => '2026-11-01', 'date_to' => '2026-11-28', 'tolerance_days' => 0, 'status' => 'analyzed', 'created_count' => 0, 'rows_json' => [],
            'result_json' => [
                'missing' => [[
                    'group' => 'Casa', 'expense_id' => 4810, 'date' => '2026-11-28', 'description' => 'Super <b>', 'memo' => $memo, 'kind' => 'split',
                    'cost' => 23200, 'paid' => 23200, 'owed' => 13700, 'insertable' => true, 'reason' => null,
                    'transactions' => [['account_id' => 'a', 'date' => '2026-11-28', 'amount' => -23200, 'payee_name' => 'Super <b>', 'memo' => $memo, 'flag_color' => 'red', 'import_id' => 'SW:4810',
                        'subtransactions' => [['amount' => -13700, 'memo' => $memo, 'category_id' => null], ['amount' => -9500, 'memo' => $memo, 'payee_id' => 'p']]]],
                ]],
                'present' => [[
                    'group' => 'Casa', 'expense_id' => 4811, 'date' => '2026-11-20', 'description' => 'Cena', 'memo' => '', 'kind' => 'sw', 'cost' => 40000, 'paid' => 0, 'owed' => 20000,
                    'transactions' => [], 'ynab' => [['id' => 'y', 'account_id' => 'cash', 'account_name' => 'Contante', 'date' => '2026-11-20', 'amount' => -20000, 'payee_name' => 'Cena', 'memo' => null]],
                ]],
                'warnings' => ['Spesa 1 in USD ignorata'], 'commits' => [],
                'summary' => ['expenses' => 2, 'missing' => 1, 'present' => 1],
            ],
        ];
    }

    public function testSplitwiseReport(): void
    {
        $r = $this->get('splitwise/10');
        $r->assertOK();
        $r->assertSee('Super &lt;b&gt;');
        $r->assertDontSee('Super <b>');
        $r->assertSee('name="expenses[]" value="4810"');
        $r->assertSee('-23,20');
        $r->assertSee('trasferimento a Splitwise');
        $r->assertSee('Spesa 1 in USD ignorata');
        $r->assertSee('Contante: <span class="neg">-20,00</span>');
    }

    public function testSplitwisePagesAskForApiKeyWhenMissing(): void
    {
        $splitwise = $this->createMock(\App\Libraries\Splitwise\SplitwiseClient::class);
        $splitwise->method('isConfigured')->willReturn(false);
        $splitwise->expects($this->never())->method('getGroups');
        Services::injectMock('splitwise', $splitwise);

        foreach (['splitwise', 'splitwise/settings'] as $url) {
            $r = $this->get($url);
            $r->assertOK();
            $r->assertSee('API key mancante');
            $r->assertSee('https://secure.splitwise.com/apps');
            $r->assertSee('splitwise.apiKey = ');
            $r->assertDontSee('name="group_ids[]"');
            $r->assertDontSee('name="since"');
        }
    }

    public function testSplitwiseFormProposesLastRunDate(): void
    {
        $splitwise = $this->createMock(\App\Libraries\Splitwise\SplitwiseClient::class);
        $splitwise->method('isConfigured')->willReturn(true);
        $splitwise->method('getGroups')->willReturn([['id' => 7, 'name' => 'Casa', 'members' => []]]);
        Services::injectMock('splitwise', $splitwise);

        $settings = $this->getMockBuilder(\App\Models\SplitwiseSettingsModel::class)->disableOriginalConstructor()->onlyMethods(['current'])->getMock();
        $settings->method('current')->willReturn(['plan_id' => self::PLAN, 'src_account_id' => 'a', 'sw_account_id' => 'a', 'group_ids' => [7]]);
        Factories::injectMock('models', \App\Models\SplitwiseSettingsModel::class, $settings);

        $r = $this->get('splitwise');
        $r->assertOK();
        $r->assertSee('Spese create o modificate dal giorno');
        $r->assertSee('name="since" value="2026-11-25"');
        $r->assertSee('Casa');
    }

    public function testFileReportRedirectsSplitwiseRuns(): void
    {
        $this->get('import/10')->assertRedirectTo('splitwise/10');
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->get('splitwise/9');
    }

    public function testHomeRedirectsToSplitwise(): void
    {
        $this->get('/')->assertRedirectTo('splitwise');
    }

    public function testImportForm(): void
    {
        $r = $this->get('import');
        $r->assertOK();
        $r->assertSee('Banca &lt;Test&gt;');
        $r->assertSee('Casa');
        $r->assertSee('name="csrf_test_name"');
    }

    public function testImportFormOffersLinkedBankAccounts(): void
    {
        $r = $this->get('import?bank_account_id=3');
        $r->assertOK();
        $r->assertSee('name="source" value="bank" checked');
        $r->assertSee('Credit Agricole Cariparma – Conto &lt;010&gt; …1234');
        $r->assertSee('name="date_from"');
        $r->assertDontSee('Vecchia carta');
    }

    public function testImportFormOffersHiddenAccountWhenAsked(): void
    {
        $r = $this->get('import?bank_account_id=4');
        $r->assertOK();
        $r->assertSee('Banca Sella – Vecchia carta');
    }

    public function testBanksPage(): void
    {
        $client = $this->createMock(EnableBankingClient::class);
        $client->method('isConfigured')->willReturn(true);
        $client->method('getAspsps')->willReturn([
            ['name' => 'Banca Sella', 'country' => 'IT', 'maximum_consent_validity' => null],
            ['name' => 'Credit Agricole Cariparma', 'country' => 'IT', 'maximum_consent_validity' => 7776000],
        ]);
        Services::injectMock('enableBanking', $client);

        $r = $this->get('banks');
        $r->assertOK();
        $r->assertSee('Conto &lt;010&gt;');
        $r->assertSee('in scadenza');
        $r->assertSee('<option value="Credit Agricole Cariparma" selected>');
        $r->assertSee(site_url('import?bank_account_id=3'));
        $r->assertSee('1 nascosto');
        $r->assertSee(site_url('banks?edit=1'));
        $r->assertDontSee('value="hide"');
        $r->assertDontSee('Conti nascosti');
        $r->assertDontSee('Vecchia carta');
    }

    public function testBanksPageEditMode(): void
    {
        $r = $this->get('banks?edit=1');
        $r->assertOK();
        $r->assertSee('action="' . site_url('banks/accounts/3') . '"');
        $r->assertSee('value="hide"');
        $r->assertSee('Conti nascosti (1)');
        $r->assertSee('value="show"');
        $r->assertSee('Vecchia carta');
        $r->assertSee('>Fine</a>');
    }

    public function testBanksCallbackRejectsUnexpectedState(): void
    {
        $r = $this->get('banks/callback?code=abc&state=forged');
        $r->assertRedirectTo('banks');
        $r->assertSessionHas('error');
    }

    public function testApiBankAccountsHideIban(): void
    {
        $json = json_decode($this->get('api/banks/accounts')->getJSON(), true);
        $this->assertSame('1234', $json['accounts'][0]['iban_last4']);
        $this->assertArrayNotHasKey('iban', $json['accounts'][0]);
        $this->assertArrayNotHasKey('uid', $json['accounts'][0]);
        $this->assertFalse($json['accounts'][0]['hidden']);
        $this->assertTrue($json['accounts'][1]['hidden']);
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

    public function testReportLeavesPossibleDuplicatesUnselected(): void
    {
        $r = $this->get('import/9');
        $r->assertSee('name="rows[]" value="1" checked');
        $r->assertDontSee('possibile duplicato');

        $run = $this->sampleRun();
        $run['result_json']['missing'][0]['duplicate'] = [
            'ynab'      => ['payee_name' => 'Amazon <b>', 'cleared' => 'reconciled'] + $run['result_json']['ynab_only'][0],
            'date_diff' => 10,
        ];
        $runs = $this->createMock(\App\Models\ImportRunModel::class);
        $runs->method('find')->willReturn($run);
        Factories::injectMock('models', \App\Models\ImportRunModel::class, $runs);

        $r = $this->get('import/9');
        $r->assertSee('name="rows[]" value="1" class="row-cb"');   // selectable, not selected
        $r->assertSee('data-target="row-cb" aria-label');
        $r->assertSee('1 possibile duplicato non selezionato');
        $r->assertSee('di «Amazon &lt;b&gt;» del 15/11/2026 (10 gg, riconciliata)');
    }

    public function testReportHidesReconciledYnabOnlyRows(): void
    {
        $r = $this->get('import/9');
        $r->assertSee('<section class="group hide-reconciled" id="ynab-only">');
        $r->assertSee('<tr class="reconciled">');
        $r->assertSee('Mostra 1 riconciliata</button>');
        $r->assertSee('Payee t5');
        $r->assertDontSee('Nessuna, a parte le riconciliate.');   // t2 is not reconciled
    }

    public function testReportLinksBackToSource(): void
    {
        $this->get('import/9')->assertSee('href="' . site_url('import?profile_id=1') . '">← Nuovo import');
        $r = $this->get('import/11');
        $r->assertSee('href="' . site_url('banks') . '">← Banche');
        $r->assertDontSee('bank_account_id=3');
    }

    public function testUnknownRunIs404(): void
    {
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->get('import/12345');
    }

    public function testProfilesPages(): void
    {
        $r = $this->get('profiles');
        $r->assertSee('Banca &lt;Test&gt;');
        $r->assertSee('1 nascosto');
        $r->assertSee(site_url('profiles?edit=1'));
        $r->assertDontSee('value="hide"');
        $r->assertDontSee('Vecchia banca');
        $this->get('profiles/new')->assertOK();
        $r = $this->get('profiles/1/edit');
        $r->assertOK();
        $r->assertSee('Prova il profilo su un file');
    }

    public function testProfilesPageEditMode(): void
    {
        $r = $this->get('profiles?edit=1');
        $r->assertOK();
        $r->assertSee('action="' . site_url('profiles/1/order') . '"');
        $r->assertSee('value="hide"');
        $r->assertSee('Profili nascosti (1)');
        $r->assertSee('value="show"');
        $r->assertSee('Vecchia banca');
        $r->assertSee('>Fine</a>');
    }

    public function testImportFormLeavesOutHiddenProfiles(): void
    {
        $this->get('import')->assertDontSee('Vecchia banca');
        $this->get('import?profile_id=2')->assertSee('Vecchia banca');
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

    public function testApiAccountsRefreshDropsCache(): void
    {
        $ynab = $this->createMock(YnabClient::class);
        $ynab->expects($this->once())->method('forgetAccounts')->with(self::PLAN);
        $ynab->method('getAccounts')->willReturn([['id' => 'n', 'name' => 'Da assegnare', 'type' => 'cash', 'closed' => false, 'balance' => 0]]);
        Services::injectMock('ynab', $ynab);

        $accounts = json_decode($this->get('api/plans/' . self::PLAN . '/accounts?refresh=1')->getJSON(), true)['accounts'];
        $this->assertSame('Da assegnare', $accounts[0]['name']);
    }

    public function testFormsHaveRefreshAccountsLink(): void
    {
        $this->get('import')->assertSee('data-refresh-accounts data-plan="plan" data-accounts="account,holding"');
        $this->get('profiles/new')->assertSee('data-refresh-accounts');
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
