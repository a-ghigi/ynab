<?php

namespace Tests\Unit;

use App\Libraries\EnableBanking\EnableBankingClient;
use App\Libraries\EnableBanking\EnableBankingMapper;
use App\Libraries\Import\ReconcileService;
use App\Libraries\Import\StatementParser;
use App\Libraries\Import\TransactionMatcher;
use App\Libraries\Ynab\YnabClient;
use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Ynab;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @internal
 */
final class ReconcileServiceTest extends CIUnitTestCase
{
    private const PLAN    = '11111111-1111-1111-1111-111111111111';
    private const ACCOUNT = '22222222-2222-2222-2222-222222222222';

    private YnabClient&MockObject $ynab;
    private ImportRunModel&MockObject $runs;
    private Ynab $config;
    private ReconcileService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ynab   = $this->createMock(YnabClient::class);
        $this->runs   = $this->createMock(ImportRunModel::class);
        $this->config = new Ynab();
        $this->config->bulkChunkSize = 2;

        $this->service = new ReconcileService($this->ynab, new StatementParser(), new TransactionMatcher(), $this->runs, $this->config);
    }

    private function profile(): array
    {
        return [
            'id'         => 7,
            'skip_rows'  => 3,
            'col_date'   => 'Data contabile',
            'col_amount' => 'Importo',
            'col_payee'  => 'Descrizione',
        ] + ImportProfileModel::defaults();
    }

    public function testAnalyzeFetchesToleranceWindowAndStoresRun(): void
    {
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->ynab->expects($this->once())
            ->method('getTransactions')
            ->with(self::PLAN, self::ACCOUNT, '2026-10-24', '2026-12-08')   // ± 3, ± 7 more for possible duplicates
            ->willReturn([
                ['id' => 't1', 'date' => '2026-11-04', 'amount' => -45300, 'payee_name' => 'Esselunga', 'deleted' => false],
                ['id' => 't2', 'date' => '2026-11-15', 'amount' => -9990, 'payee_name' => 'Manuale', 'deleted' => false],
            ]);

        $stored = null;
        $this->runs->expects($this->once())->method('insert')
            ->willReturnCallback(static function (array $data) use (&$stored) {
                $stored = $data;

                return 42;
            });

        $run = $this->service->analyze($this->profile(), SUPPORTPATH . 'fixtures/conto_semicolon.csv', 'conto.csv', self::PLAN, self::ACCOUNT, 3);

        $this->assertSame(42, $run['id']);
        $this->assertSame(7, $stored['profile_id']);
        $this->assertSame('Conto', $stored['account_name']);
        $this->assertSame('2026-11-03', $stored['date_from']);
        $this->assertSame('2026-11-28', $stored['date_to']);
        $this->assertSame(['rows' => 5, 'matched' => 1, 'to_move' => 0, 'missing' => 4, 'ynab_only' => 1], $stored['result_json']['summary']);
        $this->assertSame('t2', $stored['result_json']['ynab_only'][0]['id']);
        $this->assertCount(2, $stored['result_json']['warnings']);
    }

    public function testAnalyzeWithCheckDateUsesWiderFetchWindowAndCheckPeriod(): void
    {
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->ynab->expects($this->once())->method('getTransactions')
            ->with(self::PLAN, self::ACCOUNT, '2026-08-17', '2026-09-12')   // all dates ± 3, ± 7 more for possible duplicates
            ->willReturn([]);

        $stored = null;
        $this->runs->method('insert')->willReturnCallback(static function (array $data) use (&$stored) {
            $stored = $data;

            return 1;
        });

        $profile = [
            'delimiter'      => 'comma',
            'col_date'       => 'Data Val.',
            'col_check_date' => 'Data Op.',
            'col_amount'     => 'Importo',
            'col_memo'       => 'Descrizione',
        ] + ImportProfileModel::defaults();

        $this->service->analyze($profile, SUPPORTPATH . 'fixtures/ca_two_dates.csv', 'ca.csv', self::PLAN, self::ACCOUNT, 3);

        $this->assertSame('2026-08-31', $stored['date_from']);
        $this->assertSame('2026-09-02', $stored['date_to']);
        $this->assertSame('2026-08-31', $stored['rows_json'][0]['check_date']);
    }

    public function testAnalyzeRejectsUnknownAccount(): void
    {
        $this->ynab->method('findAccount')->willReturn(null);
        $this->expectException(\InvalidArgumentException::class);

        $this->service->analyze($this->profile(), SUPPORTPATH . 'fixtures/conto_semicolon.csv', 'conto.csv', self::PLAN, self::ACCOUNT, 3);
    }

    private function storedRun(string $status = ImportRunModel::STATUS_ANALYZED): array
    {
        $row = static fn (int $i, string $date, int $amount, string $payee, bool $insertable = true) => [
            'row' => [
                'index' => $i, 'line' => $i + 2, 'date' => $date, 'amount_milli' => $amount,
                'payee' => $payee, 'memo' => str_repeat('m', 600), 'import_id' => 'CI4:' . str_pad((string) $i, 32, '0'),
            ],
            'insertable' => $insertable,
            'reason'     => $insertable ? null : 'futura',
        ];

        return [
            'id'          => 5,
            'plan_id'     => self::PLAN,
            'account_id'  => self::ACCOUNT,
            'status'      => $status,
            'result_json' => [
                'matched'   => [],
                'missing'   => [
                    $row(0, '2026-11-03', -45300, str_repeat('P', 250)),
                    $row(1, '2026-11-05', 1250000, 'Bonifico'),
                    $row(2, '2026-11-06', -1200, 'Bar'),
                    $row(3, '2026-12-30', -100, 'Futuro', false),
                ],
                'ynab_only' => [],
                'summary'   => [],
            ],
        ];
    }

    public function testCommitSendsSelectedRowsInChunksAndMarksRun(): void
    {
        $this->runs->method('find')->with(5)->willReturn($this->storedRun());

        $sent = [];
        $this->ynab->expects($this->exactly(2))->method('createTransactions')
            ->willReturnCallback(static function (string $plan, array $txs) use (&$sent) {
                $sent[] = $txs;

                return ['transaction_ids' => array_map(static fn ($t) => 'new-' . $t['amount'], $txs), 'duplicate_import_ids' => []];
            });

        $this->runs->expects($this->once())->method('update')
            ->with(5, $this->callback(static fn (array $d) => $d['status'] === 'committed' && $d['created_count'] === 3 && $d['result_json']['commits'][0]['created'] === 3))
            ->willReturn(true);

        $commit = $this->service->commit(5, [0, 1, 2, 3]);

        $this->assertSame(3, $commit['created']);
        $this->assertSame([3], $commit['skipped']);
        $this->assertCount(2, $sent);      // chunk size 2 → 2 + 1
        $this->assertCount(2, $sent[0]);

        $tx = $sent[0][0];
        $this->assertSame(self::ACCOUNT, $tx['account_id']);
        $this->assertSame('2026-11-03', $tx['date']);
        $this->assertSame(-45300, $tx['amount']);
        $this->assertSame(200, mb_strlen($tx['payee_name']));
        $this->assertSame(500, mb_strlen($tx['memo']));
        $this->assertSame('cleared', $tx['cleared']);
        $this->assertTrue($tx['approved']);
        $this->assertSame('CI4:' . str_pad('0', 32, '0'), $tx['import_id']);
    }

    public function testCommitDropsImportIdWhereYnabWouldMergeIntoAHandEnteredTransaction(): void
    {
        $this->runs->method('find')->willReturn($this->storedRun());
        $this->runs->method('update')->willReturn(true);

        // rows 0 (-45,30 on 03/11) and 2 (-1,20 on 06/11) are selected
        $this->ynab->expects($this->once())->method('getTransactions')
            ->with(self::PLAN, self::ACCOUNT, '2026-10-24', '2026-11-16')
            ->willReturn([
                ['id' => 'a', 'date' => '2026-11-16', 'amount' => -1200, 'import_id' => null, 'deleted' => false],          // by hand, 10 days later
                ['id' => 'b', 'date' => '2026-10-24', 'amount' => -45300, 'import_id' => 'CI4:x', 'deleted' => false],      // imported: YNAB won't merge
                ['id' => 'c', 'date' => '2026-11-03', 'amount' => -45300, 'import_id' => null, 'deleted' => true],          // deleted
                ['id' => 'd', 'date' => '2026-11-03', 'amount' => -45300, 'import_id' => null, 'matched_transaction_id' => 'e'], // already merged
            ]);

        $sent = [];
        $this->ynab->method('createTransactions')->willReturnCallback(static function (string $plan, array $txs) use (&$sent) {
            $sent = array_merge($sent, $txs);

            return ['transaction_ids' => ['x', 'y'], 'duplicate_import_ids' => []];
        });

        $commit = $this->service->commit(5, [0, 2]);

        $this->assertSame('CI4:' . str_pad('0', 32, '0'), $sent[0]['import_id']);
        $this->assertNull($sent[1]['import_id']);
        $this->assertSame(1, $commit['unlinked']);
    }

    public function testCommitOnlySelectedRows(): void
    {
        $this->runs->method('find')->willReturn($this->storedRun());
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $txs) => count($txs) === 1 && $txs[0]['amount'] === -1200))
            ->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->assertSame(1, $this->service->commit(5, [2])['created']);
    }

    private function storedRunWithForeignRow(): array
    {
        $run = $this->storedRun();
        $run['result_json']['missing'][] = [
            'row' => [
                'index' => 4, 'line' => 6, 'date' => '2026-11-07', 'amount_milli' => -64420, 'currency' => 'USD',
                'payee' => 'Axosoft, LLC', 'memo' => '64,42 USD', 'import_id' => 'CI4:usd', 'check_date' => null,
            ],
            'insertable' => true,
            'reason'     => null,
        ];

        return $run;
    }

    public function testCommitRejectsAForeignRowWithoutItsEurAmount(): void
    {
        $this->runs->method('find')->willReturn($this->storedRunWithForeignRow());
        $this->runs->expects($this->never())->method('update');
        $this->ynab->expects($this->never())->method('createTransactions');
        $this->ynab->expects($this->never())->method('updateTransactions');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Inserire l'importo in EUR di Axosoft, LLC del 07/11/2026 (64,42 USD)");

        $this->service->commit(5, [2, 4], [], [], ['4' => '']);
    }

    public function testCommitCreatesAForeignRowWithTheEurAmountTypedIn(): void
    {
        $this->runs->method('find')->willReturn($this->storedRunWithForeignRow());
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $txs) => count($txs) === 1
                && $txs[0]['amount'] === -59120 && $txs[0]['import_id'] === 'CI4:usd' && $txs[0]['memo'] === '64,42 USD'))
            ->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->assertSame(1, $this->service->commit(5, [4], [], [], [4 => '59.12'])['created']);
    }

    public function testTypedAmountTakesCommaOrDotAsDecimalSeparator(): void
    {
        $this->assertSame(62940, ReconcileService::typedAmount('62,94'));
        $this->assertSame(62940, ReconcileService::typedAmount('62.94'));
        $this->assertSame(62900, ReconcileService::typedAmount(' 62,9 '));
        $this->assertSame(62000, ReconcileService::typedAmount('62'));
        $this->assertSame(1234500, ReconcileService::typedAmount('1234,5'));
        $this->assertNull(ReconcileService::typedAmount('1.234,56'));  // no thousands separator
        $this->assertNull(ReconcileService::typedAmount('1.234'));     // three decimals: ambiguous
        $this->assertNull(ReconcileService::typedAmount('-62,94'));
        $this->assertNull(ReconcileService::typedAmount('0,00'));
        $this->assertNull(ReconcileService::typedAmount(''));
        $this->assertNull(ReconcileService::typedAmount('62,94 EUR'));
    }

    public function testCommitReadsAnEurAmountTypedWithAComma(): void
    {
        $this->runs->method('find')->willReturn($this->storedRunWithForeignRow());
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $txs) => $txs[0]['amount'] === -62940))
            ->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->service->commit(5, [4], [], [], [4 => '62,94']);
    }

    public function testCommitFlagsCreatedRowsWhenTheRunAsksIt(): void
    {
        $run                            = $this->storedRun();
        $run['result_json']['flag_red'] = true;
        $this->runs->method('find')->willReturn($run);
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $txs) => ($txs[0]['flag_color'] ?? null) === 'red'))
            ->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->service->commit(5, [2]);
    }

    public function testCommitLeavesTheFlagUnsetByDefault(): void
    {
        $this->runs->method('find')->willReturn($this->storedRun());
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $txs) => ! array_key_exists('flag_color', $txs[0])))
            ->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->service->commit(5, [2]);
    }

    public function testAnalyzeMovesRedFlaggedHoldingTransactions(): void
    {
        $holdingId = '33333333-3333-3333-3333-333333333333';
        $this->ynab->method('findAccount')->willReturnCallback(static fn ($plan, $id) => match ($id) {
            self::ACCOUNT => ['id' => self::ACCOUNT, 'name' => 'Conto'],
            $holdingId    => ['id' => $holdingId, 'name' => 'Splitwise'],
            default       => null,
        });
        $this->ynab->expects($this->exactly(2))->method('getTransactions')
            ->willReturnCallback(static fn ($plan, $account) => $account === $holdingId
                ? [
                    ['id' => 'sw1', 'date' => '2026-11-04', 'amount' => -45300, 'payee_name' => 'Esselunga', 'flag_color' => 'red', 'deleted' => false],
                    // a transfer with the target account itself cannot be moved there
                    ['id' => 'to-target', 'date' => '2026-11-05', 'amount' => 1250000, 'flag_color' => 'red', 'transfer_account_id' => self::ACCOUNT, 'deleted' => false],
                    ['id' => 'transfer', 'date' => '2026-11-28', 'amount' => -312450, 'flag_color' => 'red', 'transfer_account_id' => 'other', 'deleted' => false],
                ]
                : []);

        $stored = null;
        $this->runs->method('insert')->willReturnCallback(static function (array $data) use (&$stored) {
            $stored = $data;

            return 1;
        });

        $this->service->analyze($this->profile(), SUPPORTPATH . 'fixtures/conto_semicolon.csv', 'conto.csv', self::PLAN, self::ACCOUNT, 3, $holdingId);

        $this->assertSame('Splitwise', $stored['holding_account_name']);
        $this->assertSame(['transfer', 'sw1'], array_map(static fn ($m) => $m['ynab']['id'], $stored['result_json']['to_move']));
        $this->assertSame(3, $stored['result_json']['summary']['missing']);
    }

    public function testAnalyzeRejectsHoldingEqualToTarget(): void
    {
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->expectException(\InvalidArgumentException::class);

        $this->service->analyze($this->profile(), SUPPORTPATH . 'fixtures/conto_semicolon.csv', 'conto.csv', self::PLAN, self::ACCOUNT, 3, self::ACCOUNT);
    }

    private function runWithMoves(): array
    {
        $run = $this->storedRun();
        $run['result_json']['to_move'] = [
            ['row' => ['index' => 10, 'date' => '2026-11-10', 'amount_milli' => -2000], 'ynab' => ['id' => 'sw1'], 'date_diff' => 0],
            ['row' => ['index' => 11, 'date' => '2026-11-11', 'amount_milli' => -3000], 'ynab' => ['id' => 'sw2'], 'date_diff' => 1],
        ];

        return $run;
    }

    public function testCommitMovesOnlyAccountIdAndVerifiesResult(): void
    {
        $this->runs->method('find')->willReturn($this->runWithMoves());
        $this->ynab->expects($this->never())->method('createTransactions');
        $this->ynab->expects($this->once())->method('updateTransactions')
            ->with(self::PLAN, [['id' => 'sw1', 'account_id' => self::ACCOUNT, 'flag_color' => null], ['id' => 'sw2', 'account_id' => self::ACCOUNT, 'flag_color' => null]])
            ->willReturn(['transaction_ids' => ['sw1', 'sw2'], 'transactions' => [
                ['id' => 'sw1', 'account_id' => self::ACCOUNT, 'flag_color' => null],
                ['id' => 'sw2', 'account_id' => 'still-splitwise', 'flag_color' => 'red'],    // YNAB did not move it
            ]]);
        $this->runs->expects($this->once())->method('update')->willReturn(true);

        $commit = $this->service->commit(5, [], [10, 11]);

        $this->assertSame(1, $commit['moved']);
        $this->assertSame(['sw1'], $commit['moved_ids']);
        $this->assertSame(['sw2'], $commit['move_failed_ids']);
        $this->assertSame(0, $commit['created']);
    }

    public function testCommitMovesAndCreatesTogether(): void
    {
        $this->config->bulkChunkSize = 200;
        $this->runs->method('find')->willReturn($this->runWithMoves());
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->once())->method('updateTransactions')
            ->with(self::PLAN, [['id' => 'sw2', 'account_id' => self::ACCOUNT, 'flag_color' => null]])
            ->willReturn(['transactions' => [['id' => 'sw2', 'account_id' => self::ACCOUNT, 'flag_color' => null]]]);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->willReturn(['transaction_ids' => ['n1'], 'duplicate_import_ids' => []]);

        $commit = $this->service->commit(5, [2], [11]);

        $this->assertSame(1, $commit['moved']);
        $this->assertSame(1, $commit['created']);
    }

    public function testCommitMarksSelectedMatchesAsClearedAndApproved(): void
    {
        $this->config->bulkChunkSize = 200;
        $run = $this->runWithMoves();
        $run['result_json']['to_move'][0]['ynab'] += ['cleared' => 'uncleared', 'approved' => false];
        $run['result_json']['matched'] = [
            ['row' => ['index' => 20], 'ynab' => ['id' => 'm1', 'cleared' => 'uncleared', 'approved' => false]],
            ['row' => ['index' => 21], 'ynab' => ['id' => 'm2', 'cleared' => 'uncleared', 'approved' => true]],
            ['row' => ['index' => 22], 'ynab' => ['id' => 'm3', 'cleared' => 'reconciled', 'approved' => false]], // only approved
            ['row' => ['index' => 24], 'ynab' => ['id' => 'm5', 'cleared' => 'cleared', 'approved' => true]],     // nothing to do
            ['row' => ['index' => 23], 'ynab' => ['id' => 'm4', 'cleared' => 'uncleared', 'approved' => false]], // not selected
        ];
        $this->runs->method('find')->willReturn($run);
        $this->runs->method('update')->willReturn(true);
        $this->ynab->expects($this->never())->method('createTransactions');

        $sent = [];
        $this->ynab->expects($this->exactly(2))->method('updateTransactions')
            ->willReturnCallback(static function (string $plan, array $txs) use (&$sent) {
                $sent[] = $txs;
                $back = array_map(static fn ($t) => $t + ['cleared' => 'cleared', 'approved' => true, 'account_id' => self::ACCOUNT, 'flag_color' => null], $txs);
                if ($txs[0]['id'] === 'm1') {
                    $back[1]['cleared'] = 'uncleared';     // YNAB did not change m2
                }

                return ['transactions' => $back];
            });

        $commit = $this->service->commit(5, [], [10], [20, 21, 22, 24]);

        $this->assertSame([
            [['id' => 'sw1', 'account_id' => self::ACCOUNT, 'flag_color' => null, 'cleared' => 'cleared', 'approved' => true]],   // moved → unflagged, cleared and approved
            [['id' => 'm1', 'cleared' => 'cleared', 'approved' => true], ['id' => 'm2', 'cleared' => 'cleared'], ['id' => 'm3', 'approved' => true]],
        ], $sent);
        $this->assertSame(1, $commit['moved']);
        $this->assertSame(2, $commit['cleared']);
        $this->assertSame(['m1', 'm3'], $commit['cleared_ids']);
        $this->assertSame(['m2'], $commit['clear_failed_ids']);
    }

    public function testEmptyPayeeIsSentAsNull(): void
    {
        $tx = $this->service->toYnabTransaction(
            ['date' => '2026-11-03', 'amount_milli' => -1000, 'payee' => '', 'memo' => 'POS 1234', 'import_id' => 'CI4:x'],
            self::ACCOUNT,
        );

        $this->assertNull($tx['payee_name']);
        $this->assertSame('POS 1234', $tx['memo']);
    }

    public function testRefreshRereadsYnabWithStoredRunAndKeepsHistory(): void
    {
        $holdingId = '33333333-3333-3333-3333-333333333333';
        $row       = static fn (int $i, string $date, int $amount, ?string $check = null) => [
            'index' => $i, 'line' => $i + 2, 'date' => $date, 'amount_milli' => $amount,
            'payee' => '', 'memo' => 'X' . $i, 'import_id' => 'CI4:' . $i, 'check_date' => $check,
        ];
        $oldCommit = ['created' => 2, 'transaction_ids' => ['a', 'b'], 'duplicate_import_ids' => [], 'skipped' => [], 'committed_at' => '2026-11-29 10:00:00'];

        $this->runs->method('find')->with(5)->willReturn([
            'id' => 5, 'plan_id' => self::PLAN, 'account_id' => self::ACCOUNT, 'holding_account_id' => $holdingId,
            'tolerance_days' => 2, 'status' => ImportRunModel::STATUS_COMMITTED, 'created_count' => 2,
            'rows_json'   => [$row(0, '2026-11-10', -1000, '2026-11-12'), $row(1, '2026-11-20', -2000)],
            'result_json' => ['warnings' => ['Riga 9 ignorata'], 'commit' => $oldCommit],   // run confirmed before the history existed
        ]);

        // same window as analyze: all dates (main and check) ± tolerance, 7 days wider on the target account
        $calls = [];
        $this->ynab->expects($this->exactly(2))->method('getTransactions')
            ->willReturnCallback(static function ($plan, $account, $since, $until) use (&$calls, $holdingId) {
                $calls[] = [$account, $since, $until];

                return $account === $holdingId ? [] : [   // row 0 was added on YNAB meanwhile
                    ['id' => 'new', 'date' => '2026-11-12', 'amount' => -1000, 'deleted' => false],
                ];
            });

        $saved = null;
        $this->runs->expects($this->once())->method('update')
            ->willReturnCallback(static function ($id, array $data) use (&$saved) {
                $saved = $data;

                return true;
            });

        $run = $this->service->refresh(5);

        $this->assertSame([[self::ACCOUNT, '2026-11-01', '2026-11-29'], [$holdingId, '2026-11-08', '2026-11-22']], $calls);
        $this->assertSame(ImportRunModel::STATUS_ANALYZED, $saved['status']);
        $this->assertSame(['rows' => 2, 'matched' => 1, 'to_move' => 0, 'missing' => 1, 'ynab_only' => 0], $saved['result_json']['summary']);
        $this->assertSame('new', $saved['result_json']['matched'][0]['ynab']['id']);
        $this->assertSame(['Riga 9 ignorata'], $saved['result_json']['warnings']);
        $this->assertSame([$oldCommit], $saved['result_json']['commits']);
        $this->assertNotEmpty($saved['result_json']['refreshed_at']);
        $this->assertSame($saved['result_json'], $run['result_json']);
        $this->assertSame(5, $run['id']);
    }

    public function testCommitAfterRefreshAppendsToHistoryAndSumsCreated(): void
    {
        $run                               = $this->storedRun();
        $run['created_count']              = 2;
        $run['result_json']['commits']     = [['created' => 2, 'committed_at' => '2026-11-29 10:00:00']];
        $this->runs->method('find')->willReturn($run);
        $this->ynab->method('createTransactions')->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);

        $this->runs->expects($this->once())->method('update')
            ->with(5, $this->callback(static fn (array $d) => $d['created_count'] === 3
                && count($d['result_json']['commits']) === 2
                && $d['result_json']['commits'][1]['created'] === 1
                && ! isset($d['result_json']['commit'])))
            ->willReturn(true);

        $this->service->commit(5, [2]);
    }

    public function testRefreshUnknownRun(): void
    {
        $this->runs->method('find')->willReturn(null);
        $this->expectException(\InvalidArgumentException::class);

        $this->service->refresh(99);
    }

    public function testCommitTwiceIsRejected(): void
    {
        $this->runs->method('find')->willReturn($this->storedRun(ImportRunModel::STATUS_COMMITTED));
        $this->ynab->expects($this->never())->method('createTransactions');
        $this->expectException(DomainException::class);

        $this->service->commit(5, [0]);
    }

    public function testCommitWithNothingInsertable(): void
    {
        $this->runs->method('find')->willReturn($this->storedRun());
        $this->ynab->expects($this->never())->method('createTransactions');
        $this->expectException(\InvalidArgumentException::class);

        $this->service->commit(5, [3]);
    }

    private function bankService(EnableBankingClient $bank): ReconcileService
    {
        return new ReconcileService($this->ynab, new StatementParser(), new TransactionMatcher(), $this->runs, $this->config, $bank, new EnableBankingMapper());
    }

    private static function bankAccount(): array
    {
        return ['id' => 3, 'uid' => 'uid-1', 'iban' => 'IT00X0000000000000000001234', 'name' => 'ROSSI', 'details' => 'Conto 010', 'aspsp_name' => 'Credit Agricole Cariparma'];
    }

    public function testAnalyzeBankReadsTheBankAndStoresABankRun(): void
    {
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->expects($this->once())->method('getTransactions')->with('uid-1', '2026-11-01', '2026-11-30')->willReturn([
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '45.30'], 'credit_debit_indicator' => 'DBIT', 'status' => 'BOOK',
                'booking_date' => '2026-11-04', 'value_date' => '2026-11-03', 'creditor' => ['name' => 'Esselunga'], 'remittance_information' => ['POS']],
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '1500'], 'credit_debit_indicator' => 'CRDT', 'status' => 'BOOK',
                'booking_date' => '2026-11-27', 'value_date' => '2026-11-27', 'debtor' => ['name' => 'Ditta'], 'remittance_information' => ['Stipendio']],
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '9.99'], 'credit_debit_indicator' => 'DBIT', 'status' => 'PDNG', 'booking_date' => '2026-11-29'],
        ]);
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->ynab->expects($this->once())->method('getTransactions')
            ->with(self::PLAN, self::ACCOUNT, '2026-10-25', '2026-12-06')   // all dates (booking and value) ± 2, ± 7 more for possible duplicates
            ->willReturn([['id' => 't1', 'date' => '2026-11-04', 'amount' => -45300, 'payee_name' => 'Esselunga', 'deleted' => false]]);

        $stored = null;
        $this->runs->method('insert')->willReturnCallback(static function (array $data) use (&$stored) {
            $stored = $data;

            return 8;
        });

        $run = $this->bankService($bank)->analyzeBank(self::bankAccount(), '2026-11-01', '2026-11-30', self::PLAN, self::ACCOUNT, 2);

        $this->assertSame(8, $run['id']);
        $this->assertSame(ImportRunModel::SOURCE_BANK, $stored['source']);
        $this->assertNull($stored['profile_id']);
        $this->assertSame(3, $stored['bank_account_id']);
        $this->assertSame('Credit Agricole Cariparma – Conto 010 …1234', $stored['filename']);
        $this->assertSame('2026-11-03', $stored['date_from']);
        $this->assertSame('2026-11-27', $stored['date_to']);
        $this->assertSame(['rows' => 2, 'matched' => 1, 'to_move' => 0, 'missing' => 1, 'ynab_only' => 0], $stored['result_json']['summary']);
        $this->assertSame(1500000, $stored['result_json']['missing'][0]['row']['amount_milli']);
        $this->assertStringStartsWith('CI4:', $stored['result_json']['missing'][0]['row']['import_id']);
        $this->assertStringContainsString('non ancora contabilizzati', $stored['result_json']['warnings'][0]);
    }

    public function testAnalyzeBankYnabOnlyStartsAtTheRequestedDate(): void
    {
        // asked from 12/09: the oldest movement is booked 14/09, operation (value) date 10/09
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->method('getTransactions')->willReturn([
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '100'], 'credit_debit_indicator' => 'DBIT', 'status' => 'BOOK',
                'booking_date' => '2026-09-14', 'value_date' => '2026-09-10', 'creditor' => ['name' => 'Tamoil'], 'remittance_information' => ['POS']],
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '250'], 'credit_debit_indicator' => 'CRDT', 'status' => 'BOOK',
                'booking_date' => '2026-09-20', 'value_date' => '2026-09-20', 'debtor' => ['name' => 'Michela'], 'remittance_information' => ['Spese']],
        ]);
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->ynab->method('getTransactions')->willReturn([
            ['id' => 'tamoil', 'date' => '2026-09-10', 'amount' => -100000, 'payee_name' => 'Benzinaio', 'deleted' => false],
            ['id' => 'bonifico', 'date' => '2026-09-11', 'amount' => -100000, 'payee_name' => 'Antonio', 'deleted' => false],   // booked 11/09: never asked
            ['id' => 'spese', 'date' => '2026-09-20', 'amount' => 250000, 'payee_name' => 'Michela', 'deleted' => false],
        ]);

        $stored = null;
        $this->runs->method('insert')->willReturnCallback(static function (array $data) use (&$stored) {
            $stored = $data;

            return 9;
        });

        $this->bankService($bank)->analyzeBank(self::bankAccount(), '2026-09-12', null, self::PLAN, self::ACCOUNT, 3);

        $this->assertSame('2026-09-12', $stored['date_from']);
        $this->assertSame('2026-09-20', $stored['date_to']);
        $this->assertSame(2, $stored['result_json']['summary']['matched']);
        $this->assertSame([], $stored['result_json']['ynab_only']);
    }

    public function testAnalyzeBankWithoutBookedMovements(): void
    {
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->method('getTransactions')->willReturn([]);
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);
        $this->runs->expects($this->never())->method('insert');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('data più recente');   // empty list: hint about a start date too far back
        $this->bankService($bank)->analyzeBank(self::bankAccount(), '2026-11-01', null, self::PLAN, self::ACCOUNT, 2);
    }

    public function testAnalyzeBankWithOnlyPendingMovementsShowsWarnings(): void
    {
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->method('getTransactions')->willReturn([
            ['transaction_amount' => ['currency' => 'EUR', 'amount' => '9.99'], 'credit_debit_indicator' => 'DBIT', 'status' => 'PDNG', 'booking_date' => '2026-11-29'],
        ]);
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Conto']);

        try {
            $this->bankService($bank)->analyzeBank(self::bankAccount(), '2026-11-01', null, self::PLAN, self::ACCOUNT, 2);
            $this->fail('InvalidArgumentException attesa');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('non ancora contabilizzati', $e->getMessage());
            $this->assertStringNotContainsString('data più recente', $e->getMessage());
        }
    }

    public function testAnalyzeBankReadsCardsMonthByMonth(): void
    {
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->expects($this->never())->method('getTransactions');
        $bank->expects($this->once())->method('getTransactionsByMonth')->with('uid-1', '2026-11-01', '2026-12-09')->willReturn([]);
        $this->ynab->method('findAccount')->willReturn(['id' => self::ACCOUNT, 'name' => 'Carta']);

        $this->expectException(\InvalidArgumentException::class);
        $this->bankService($bank)->analyzeBank(['cash_account_type' => 'CARD'] + self::bankAccount(), '2026-11-01', '2026-12-09', self::PLAN, self::ACCOUNT, 2);
    }

    public function testAnalyzeBankRejectsBadDates(): void
    {
        $bank = $this->createMock(EnableBankingClient::class);
        $bank->expects($this->never())->method('getTransactions');

        $this->expectException(\InvalidArgumentException::class);
        $this->bankService($bank)->analyzeBank(self::bankAccount(), '2026-11-30', '2026-11-01', self::PLAN, self::ACCOUNT, 2);
    }

    public function testCommitAcceptsBankRuns(): void
    {
        $run           = $this->storedRun();
        $run['source'] = ImportRunModel::SOURCE_BANK;
        $this->runs->method('find')->willReturn($run);
        $this->ynab->expects($this->once())->method('createTransactions')->willReturn(['transaction_ids' => ['x'], 'duplicate_import_ids' => []]);
        $this->runs->method('update')->willReturn(true);

        $this->assertSame(1, $this->service->commit(5, [2])['created']);
    }

    public function testSplitwiseRunsAreStillRejected(): void
    {
        $run           = $this->storedRun();
        $run['source'] = ImportRunModel::SOURCE_SPLITWISE;
        $this->runs->method('find')->willReturn($run);

        $this->expectException(\InvalidArgumentException::class);
        $this->service->commit(5, [2]);
    }
}
