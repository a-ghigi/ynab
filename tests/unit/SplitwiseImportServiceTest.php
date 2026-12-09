<?php

namespace Tests\Unit;

use App\Libraries\Splitwise\SplitwiseClient;
use App\Libraries\Splitwise\SplitwiseImportService;
use App\Libraries\Splitwise\SplitwiseMapper;
use App\Libraries\Ynab\YnabClient;
use App\Models\ImportRunModel;
use App\Models\SplitwiseSettingsModel;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Splitwise;
use Config\Ynab;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @internal
 */
final class SplitwiseImportServiceTest extends CIUnitTestCase
{
    private const PLAN = '11111111-1111-1111-1111-111111111111';
    private const SRC  = '22222222-2222-2222-2222-222222222222';
    private const SW   = '33333333-3333-3333-3333-333333333333';

    private SplitwiseClient&MockObject $splitwise;
    private YnabClient&MockObject $ynab;
    private ImportRunModel&MockObject $runs;
    private SplitwiseSettingsModel&MockObject $settings;
    private SplitwiseImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->splitwise = $this->createMock(SplitwiseClient::class);
        $this->ynab      = $this->createMock(YnabClient::class);
        $this->runs      = $this->createMock(ImportRunModel::class);
        $this->settings  = $this->createMock(SplitwiseSettingsModel::class);

        $this->service = new SplitwiseImportService(
            $this->splitwise,
            $this->ynab,
            new SplitwiseMapper(),
            $this->runs,
            $this->settings,
            new Ynab(),
            new Splitwise(),
        );
    }

    private static function expense(int $id, string $paid, string $owed, string $otherPaid, string $otherOwed, string $date = '2026-11-10T12:00:00Z'): array
    {
        return [
            'id' => $id, 'description' => 'Spesa ' . $id, 'cost' => '20.0', 'currency_code' => 'EUR',
            'date' => $date, 'payment' => false, 'deleted_at' => null,
            'users' => [
                ['user_id' => 1, 'paid_share' => $paid, 'owed_share' => $owed],
                ['user_id' => 2, 'paid_share' => $otherPaid, 'owed_share' => $otherOwed],
            ],
        ];
    }

    public function testAnalyzeStoresMissingAndPresentExpenses(): void
    {
        $this->settings->method('current')->willReturn([
            'plan_id' => self::PLAN, 'src_account_id' => self::SRC, 'sw_account_id' => self::SW, 'group_ids' => [7],
        ]);
        $this->ynab->method('findAccount')->willReturnCallback(static fn ($plan, $id) => [
            'id' => $id, 'name' => $id === self::SRC ? 'Conto' : 'Splitwise', 'transfer_payee_id' => 'payee-' . $id,
        ]);
        $this->splitwise->method('getCurrentUser')->willReturn(['id' => 1, 'first_name' => 'Angelo']);
        $this->splitwise->method('getGroups')->willReturn([['id' => 7, 'name' => 'Casa', 'members' => [
            ['id' => 1, 'first_name' => 'Angelo'], ['id' => 2, 'first_name' => 'Michela'],
        ]]]);
        $this->splitwise->expects($this->once())->method('getExpenses')
            ->with(7, '2026-11-01T00:00:00+01:00')
            ->willReturn([
                self::expense(100, '20.0', '10.0', '0.0', '10.0'),
                self::expense(101, '0.0', '10.0', '20.0', '10.0'),
                // entered after since, but dated before it: included
                self::expense(102, '10.0', '10.0', '0.0', '0.0', '2026-10-20T12:00:00Z'),
            ]);
        $this->ynab->expects($this->never())->method('getTransactions');
        $this->ynab->expects($this->once())->method('getPlanTransactions')
            ->with(self::PLAN, '2026-10-20')
            ->willReturn([
                ['id' => 'y1', 'account_id' => self::SW, 'account_name' => 'Splitwise', 'date' => '2026-11-10', 'amount' => -10000, 'import_id' => 'SW:101', 'memo' => null],
                // recorded by hand on another account: recognized by the memo
                ['id' => 'y2', 'account_id' => 'cash', 'account_name' => 'Contante', 'date' => '2026-10-20', 'amount' => -10000, 'import_id' => null, 'memo' => 'Splitwise (102) - Michela,Angelo'],
            ]);

        $stored = null;
        $this->runs->expects($this->once())->method('insert')->willReturnCallback(static function (array $data) use (&$stored) {
            $stored = $data;

            return 5;
        });

        $run = $this->service->analyze('2026-11-01');

        $this->assertSame(5, $run['id']);
        $this->assertSame('splitwise', $stored['source']);
        $this->assertSame('Splitwise: Casa', $stored['filename']);
        $this->assertSame(self::SRC, $stored['account_id']);
        $this->assertSame(self::SW, $stored['holding_account_id']);
        $this->assertSame(['expenses' => 3, 'missing' => 1, 'present' => 2], $stored['result_json']['summary']);
        $this->assertSame([100], array_column($stored['result_json']['missing'], 'expense_id'));
        $this->assertSame([101, 102], array_column($stored['result_json']['present'], 'expense_id'));
        $this->assertSame('Contante', $stored['result_json']['present'][1]['ynab'][0]['account_name']);
        $this->assertSame('2026-10-20', $stored['date_from']);
        $this->assertSame('2026-11-10', $stored['date_to']);
        $this->assertSame('2026-11-01', $stored['result_json']['settings']['since']);
        $missing = $stored['result_json']['missing'][0];
        $this->assertSame(100, $missing['expense_id']);
        $this->assertSame('Casa', $missing['group']);
        $this->assertSame('payee-' . self::SW, $missing['transactions'][0]['subtransactions'][1]['payee_id']);
    }

    public function testCommitCreatesSelectedTransactionsWithDefaults(): void
    {
        $tx = static fn (string $importId, string $account = self::SRC) => ['account_id' => $account, 'date' => '2026-11-10', 'amount' => -1000, 'flag_color' => 'red', 'import_id' => $importId];
        $this->runs->method('find')->willReturn([
            'id' => 5, 'source' => 'splitwise', 'plan_id' => self::PLAN, 'account_id' => self::SRC, 'holding_account_id' => self::SW, 'status' => 'analyzed', 'created_count' => 0,
            'result_json' => [
                'missing' => [
                    ['expense_id' => 1, 'insertable' => true, 'transactions' => [$tx('SW:1'), $tx('SW:1:sw', self::SW)]],
                    ['expense_id' => 2, 'insertable' => true, 'transactions' => [$tx('SW:2')]],
                    ['expense_id' => 3, 'insertable' => false, 'transactions' => [$tx('SW:3')]],
                ],
                'present' => [], 'commits' => [],
            ],
        ]);
        $this->ynab->expects($this->once())->method('createTransactions')
            ->with(self::PLAN, $this->callback(static fn (array $p) => array_column($p, 'import_id') === ['SW:1', 'SW:1:sw']
                // source account: cleared later by its statement import; Splitwise account: cleared now
                && $p[0]['cleared'] === 'uncleared' && $p[1]['cleared'] === 'cleared'
                && $p[0]['approved'] === false && $p[1]['approved'] === true && $p[0]['flag_color'] === 'red'))
            ->willReturn(['transaction_ids' => ['a', 'b'], 'duplicate_import_ids' => []]);
        $this->runs->expects($this->once())->method('update')
            ->with(5, $this->callback(static fn (array $d) => $d['status'] === 'committed' && $d['created_count'] === 2));

        $commit = $this->service->commit(5, [1, 3]);

        $this->assertSame(2, $commit['created']);
        $this->assertSame([3], $commit['skipped']);
    }

    public function testCommitClearsTransferCounterpartsOnSplitwise(): void
    {
        $this->runs->method('find')->willReturn([
            'id' => 6, 'source' => 'splitwise', 'plan_id' => self::PLAN, 'holding_account_id' => self::SW, 'status' => 'analyzed', 'created_count' => 0,
            'result_json' => [
                'missing' => [['expense_id' => 1, 'insertable' => true, 'transactions' => [['account_id' => self::SRC, 'date' => '2026-11-10', 'amount' => -2000, 'import_id' => 'SW:1']]]],
                'present' => [], 'commits' => [],
            ],
        ]);
        $this->ynab->method('createTransactions')->willReturn([
            'transaction_ids'      => ['a', 'b'],
            'duplicate_import_ids' => [],
            'transactions'         => [
                // split: one subtransaction is a transfer to Splitwise
                ['id' => 'a', 'subtransactions' => [
                    ['id' => 'a1', 'transfer_account_id' => null, 'transfer_transaction_id' => null],
                    ['id' => 'a2', 'transfer_account_id' => self::SW, 'transfer_transaction_id' => 'cp-a2'],
                ]],
                // whole transfer (settle up)
                ['id' => 'b', 'transfer_account_id' => self::SW, 'transfer_transaction_id' => 'cp-b', 'subtransactions' => []],
            ],
        ]);
        $this->ynab->expects($this->once())->method('updateTransactions')
            ->with(self::PLAN, [['id' => 'cp-a2', 'cleared' => 'cleared', 'approved' => true], ['id' => 'cp-b', 'cleared' => 'cleared', 'approved' => true]])
            ->willReturn(['transaction_ids' => ['cp-a2', 'cp-b']]);

        $commit = $this->service->commit(6, [1]);

        $this->assertSame(2, $commit['counterparts_cleared']);
    }

    public function testCounterpartFailureDoesNotUndoTheImport(): void
    {
        $this->runs->method('find')->willReturn([
            'id' => 7, 'source' => 'splitwise', 'plan_id' => self::PLAN, 'holding_account_id' => self::SW, 'status' => 'analyzed', 'created_count' => 0,
            'result_json' => [
                'missing' => [['expense_id' => 1, 'insertable' => true, 'transactions' => [['account_id' => self::SRC, 'date' => '2026-11-10', 'amount' => -2000, 'import_id' => 'SW:1']]]],
                'present' => [], 'commits' => [],
            ],
        ]);
        $this->ynab->method('createTransactions')->willReturn([
            'transaction_ids' => ['b'], 'duplicate_import_ids' => [],
            'transactions'    => [['id' => 'b', 'transfer_account_id' => self::SW, 'transfer_transaction_id' => 'cp-b']],
        ]);
        $this->ynab->method('updateTransactions')->willThrowException(new \App\Libraries\Ynab\YnabException('rate limit'));
        $this->runs->expects($this->once())->method('update')
            ->with(7, $this->callback(static fn (array $d) => $d['status'] === 'committed'));

        $commit = $this->service->commit(7, [1]);

        $this->assertSame(1, $commit['created']);
        $this->assertSame('rate limit', $commit['counterparts_error']);
    }

    public function testFileRunsAreRejected(): void
    {
        $this->runs->method('find')->willReturn(['id' => 5, 'source' => 'file', 'status' => 'analyzed']);

        $this->expectException(\InvalidArgumentException::class);
        $this->service->commit(5, [1]);
    }
}
