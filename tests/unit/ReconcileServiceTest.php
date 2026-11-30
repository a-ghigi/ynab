<?php

namespace Tests\Unit;

use App\Libraries\Import\ReconcileService;
use App\Libraries\Import\StatementParser;
use App\Libraries\Import\TransactionMatcher;
use App\Libraries\Ynab\YnabClient;
use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Ynab;
use DomainException;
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
            ->with(self::PLAN, self::ACCOUNT, '2026-10-31', '2026-12-01')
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
        $this->assertSame(['rows' => 5, 'matched' => 1, 'missing' => 4, 'ynab_only' => 1], $stored['result_json']['summary']);
        $this->assertSame('t2', $stored['result_json']['ynab_only'][0]['id']);
        $this->assertCount(2, $stored['result_json']['warnings']);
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
            ->with(5, $this->callback(static fn (array $d) => $d['status'] === 'committed' && $d['created_count'] === 3 && $d['result_json']['commit']['created'] === 3))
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
        $this->assertFalse($tx['approved']);
        $this->assertSame('CI4:' . str_pad('0', 32, '0'), $tx['import_id']);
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
}
