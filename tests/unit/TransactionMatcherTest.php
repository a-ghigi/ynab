<?php

namespace Tests\Unit;

use App\Libraries\Import\StatementRow;
use App\Libraries\Import\TransactionMatcher;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class TransactionMatcherTest extends CIUnitTestCase
{
    private TransactionMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new TransactionMatcher();
    }

    private function row(int $i, string $date, int $amount, string $payee = 'X'): StatementRow
    {
        return new StatementRow($i, $i + 2, $date, $amount, $payee, '');
    }

    private function tx(string $id, string $date, int $amount, array $extra = []): array
    {
        return $extra + ['id' => $id, 'date' => $date, 'amount' => $amount, 'payee_name' => 'X', 'memo' => null, 'deleted' => false];
    }

    private function doMatch(array $rows, array $txs, int $tol = 3): array
    {
        return $this->matcher->match($rows, $txs, $tol, '2026-11-29');
    }

    public function testExactMatch(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-11-10', -5000)], [$this->tx('a', '2026-11-10', -5000)]);

        $this->assertCount(1, $r['matched']);
        $this->assertSame('a', $r['matched'][0]['ynab']['id']);
        $this->assertSame(0, $r['matched'][0]['date_diff']);
        $this->assertSame([], $r['missing']);
        $this->assertSame([], $r['ynab_only']);
    }

    public function testDateWithinAndOutsideTolerance(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-11-10', -5000)], [$this->tx('a', '2026-11-13', -5000)]);
        $this->assertCount(1, $r['matched']);
        $this->assertSame(3, $r['matched'][0]['date_diff']);

        $r = $this->doMatch([$this->row(0, '2026-11-10', -5000)], [$this->tx('a', '2026-11-14', -5000)]);
        $this->assertCount(0, $r['matched']);
        $this->assertCount(1, $r['missing']);
        $this->assertSame([], $r['ynab_only']); // 14/11 is outside the file range [10/11, 10/11]
    }

    public function testDifferentAmountIsNotMatched(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-11-10', -5000)], [$this->tx('a', '2026-11-10', -5001)]);

        $this->assertCount(1, $r['missing']);
        $this->assertCount(1, $r['ynab_only']);
    }

    public function testDuplicatesArePairedOneToOne(): void
    {
        $rows = [$this->row(0, '2026-11-05', -1200), $this->row(1, '2026-11-05', -1200)];

        $r = $this->doMatch($rows, [$this->tx('a', '2026-11-05', -1200)]);
        $this->assertCount(1, $r['matched']);
        $this->assertCount(1, $r['missing']);

        $r = $this->doMatch($rows, [$this->tx('a', '2026-11-05', -1200), $this->tx('b', '2026-11-06', -1200)]);
        $this->assertCount(2, $r['matched']);
        $this->assertSame([], $r['missing']);
    }

    public function testClosestDateWinsGlobally(): void
    {
        // row0 (10/11) could take a or b; row1 (12/11) only b is closest → row0 must take a.
        $rows = [$this->row(0, '2026-11-10', -1000), $this->row(1, '2026-11-12', -1000)];
        $txs  = [$this->tx('a', '2026-11-09', -1000), $this->tx('b', '2026-11-12', -1000)];

        $r = $this->doMatch($rows, $txs);
        $pairs = array_column(array_map(static fn ($m) => [$m['row']['index'], $m['ynab']['id']], $r['matched']), 1, 0);
        ksort($pairs);
        $this->assertSame([0 => 'a', 1 => 'b'], $pairs);
    }

    public function testDescriptionSimilarityBreaksTies(): void
    {
        $rows = [$this->row(0, '2026-11-10', -1000, 'ESSELUNGA MILANO'), $this->row(1, '2026-11-10', -1000, 'NETFLIX')];
        $txs  = [
            $this->tx('n', '2026-11-10', -1000, ['payee_name' => 'Netflix']),
            $this->tx('e', '2026-11-10', -1000, ['payee_name' => 'Esselunga']),
        ];

        $r = $this->doMatch($rows, $txs);
        $pairs = [];
        foreach ($r['matched'] as $m) {
            $pairs[$m['row']['index']] = $m['ynab']['id'];
        }
        ksort($pairs);
        $this->assertSame([0 => 'e', 1 => 'n'], $pairs);
    }

    public function testImportIdMatchWinsEvenIfDateDiffers(): void
    {
        $row           = $this->row(0, '2026-11-10', -1000);
        $row->importId = 'CI4:abc';

        $r = $this->doMatch([$row], [
            $this->tx('plain', '2026-11-10', -1000),
            $this->tx('imported', '2026-11-20', -1000, ['import_id' => 'CI4:abc']),
        ], 0);

        $this->assertSame('imported', $r['matched'][0]['ynab']['id']);
        $this->assertSame('import_id', $r['matched'][0]['method']);
        $this->assertSame('plain', $r['ynab_only'][0]['id']);
    }

    public function testDeletedYnabTransactionsAreIgnored(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-11-10', -1000)], [$this->tx('a', '2026-11-10', -1000, ['deleted' => true])]);

        $this->assertCount(1, $r['missing']);
        $this->assertSame([], $r['ynab_only']);
    }

    public function testYnabOnlyLimitedToFileRange(): void
    {
        $rows = [$this->row(0, '2026-11-05', -1000), $this->row(1, '2026-11-20', -2000)];
        $txs  = [
            $this->tx('before', '2026-11-03', -777),
            $this->tx('inside', '2026-11-12', -777, ['transfer_account_id' => 'x']),
            $this->tx('after', '2026-11-22', -777),
        ];

        $r = $this->doMatch($rows, $txs);

        $this->assertSame(['inside'], array_column($r['ynab_only'], 'id'));
        $this->assertTrue($r['ynab_only'][0]['is_transfer']);
    }

    public function testFutureRowsAreNotInsertable(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-12-05', -1000), $this->row(1, '2026-11-29', -1000)], []);

        $this->assertFalse($r['missing'][0]['insertable']);
        $this->assertNotNull($r['missing'][0]['reason']);
        $this->assertTrue($r['missing'][1]['insertable']);
    }
}
