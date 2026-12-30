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

    public function testPossibleDuplicateJustOutOfTolerance(): void
    {
        // Nexi: "Amazon.it" of 08/11 became "Amazon.it*FR9AN0PJ5" of 12/11 once booked
        $row = $this->row(0, '2026-11-12', -5930, 'Amazon.it*FR9AN0PJ5');
        $tx  = fn (string $date, array $extra = []): array => $this->tx('a', $date, -5930, $extra + ['payee_name' => 'Amazon']);

        $r = $this->doMatch([$row], [$tx('2026-11-08')]);
        $this->assertSame([], $r['matched']);
        $this->assertTrue($r['missing'][0]['insertable']);
        $this->assertSame('a', $r['missing'][0]['duplicate']['ynab']['id']);
        $this->assertSame(4, $r['missing'][0]['duplicate']['date_diff']);

        // last day of the window (tolerance 3 + 7), then one day more
        $this->assertNotNull($this->doMatch([$row], [$tx('2026-11-02')])['missing'][0]['duplicate']);
        $this->assertNull($this->doMatch([$row], [$tx('2026-11-01')])['missing'][0]['duplicate']);

        // another payee
        $this->assertNull($this->doMatch([$row], [$tx('2026-11-08', ['payee_name' => 'Esselunga'])])['missing'][0]['duplicate']);
    }

    public function testTransactionAlreadyMatchedIsNotAPossibleDuplicate(): void
    {
        $r = $this->doMatch(
            [$this->row(0, '2026-11-08', -5930, 'Amazon.it'), $this->row(1, '2026-11-12', -5930, 'Amazon.it')],
            [$this->tx('a', '2026-11-08', -5930, ['payee_name' => 'Amazon'])],
        );

        $this->assertCount(1, $r['matched']);
        $this->assertNull($r['missing'][0]['duplicate']);
    }

    public function testForeignRowMatchesByImportIdOnly(): void
    {
        $usd       = new StatementRow(0, 1, '2026-11-10', -64420, 'Axosoft', '64,42 USD', null, 'USD');
        $created   = new StatementRow(1, 2, '2026-11-11', -10000, 'Bitwarden', '10,00 USD', null, 'USD');
        $created->importId = 'CI4:usd';

        $r = $this->doMatch([$usd, $created], [
            $this->tx('a', '2026-11-10', -64420),                          // same number, but in EUR
            $this->tx('b', '2026-11-11', -9230, ['import_id' => 'CI4:usd']), // created with the amount typed in
        ]);

        $this->assertCount(1, $r['matched']);
        $this->assertSame('b', $r['matched'][0]['ynab']['id']);
        $this->assertSame('import_id', $r['matched'][0]['method']);
        $this->assertSame('USD', $r['missing'][0]['row']['currency']);
        $this->assertTrue($r['missing'][0]['insertable']);
        $this->assertSame('a', $r['ynab_only'][0]['id']);
    }

    public function testImportIdsOfAccountCurrencyRowsDoNotChange(): void
    {
        $eur = new StatementRow(0, 1, '2026-11-10', -1200, 'Bar', 'caffè');
        $usd = new StatementRow(1, 2, '2026-11-10', -1200, 'Bar', 'caffè', null, 'USD');
        StatementRow::assignImportIds([$eur, $usd], 'acc');

        $this->assertSame('CI4:' . substr(sha1('acc|2026-11-10|-1200|bar|caffè|1'), 0, 32), $eur->importId);
        $this->assertNotSame($eur->importId, $usd->importId);
        $this->assertSame('USD', StatementRow::fromArray($usd->toArray())->currency);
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

    public function testShortPayeeContainedInLongBankTextWins(): void
    {
        // real case: two YNAB -5,00 on the same day, one file row (Rex Bar)
        $row = new StatementRow(0, 152, '2026-09-06', -5000, '',
            'PAGAMENTO TRAMITE POS - POS CARTA CA DEBIT VISA N. ****8947 DEL 06/09/26 ORE 09:00 C/O REX BAR RIMINI RN ITA');
        $txs = [
            $this->tx('transfer', '2026-09-06', -5000, ['payee_name' => 'Transfer : Splitwise', 'memo' => 'Splitwise: Brace 11-25', 'transfer_account_id' => 'sw']),
            $this->tx('rex', '2026-09-06', -5000, ['payee_name' => 'Il Rex']),
        ];

        $r = $this->doMatch([$row], $txs);

        $this->assertSame('rex', $r['matched'][0]['ynab']['id']);
        $this->assertSame(['transfer'], array_column($r['ynab_only'], 'id'));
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

    public function testRedFlaggedHoldingTransactionIsProposedForMove(): void
    {
        $rows    = [$this->row(0, '2026-11-10', -2500, 'PIZZERIA'), $this->row(1, '2026-11-11', -900)];
        $holding = [
            $this->tx('sw-red', '2026-11-12', -2500, ['flag_color' => 'red', 'payee_name' => 'Pizzeria']),
            $this->tx('sw-blue', '2026-11-11', -900, ['flag_color' => 'blue']),         // not red
        ];

        $r = $this->matcher->match($rows, [], 3, '2026-11-29', $holding);

        $this->assertCount(1, $r['to_move']);
        $this->assertSame(0, $r['to_move'][0]['row']['index']);
        $this->assertSame('sw-red', $r['to_move'][0]['ynab']['id']);
        $this->assertSame(2, $r['to_move'][0]['date_diff']);
        $this->assertSame([1], array_map(static fn ($m) => $m['row']['index'], $r['missing']));
        $this->assertSame([], $r['ynab_only']);   // holding transactions never end up in ynab_only
    }

    public function testTargetAccountMatchWinsOverHolding(): void
    {
        $rows = [$this->row(0, '2026-11-10', -2500)];

        $r = $this->matcher->match($rows, [$this->tx('bank', '2026-11-10', -2500)], 3, '2026-11-29', [
            $this->tx('sw', '2026-11-10', -2500, ['flag_color' => 'red']),
        ]);

        $this->assertCount(1, $r['matched']);
        $this->assertSame([], $r['to_move']);
    }

    public function testRedFlaggedHoldingTransferIsProposedForMove(): void
    {
        $rows    = [$this->row(0, '2026-12-12', -50000, 'GFM*GoFundMe')];
        $holding = [$this->tx('sw-transfer', '2026-12-12', -50000, ['flag_color' => 'red', 'payee_name' => 'Transfer : Splitwise', 'transfer_account_id' => 'sw'])];

        $r = $this->matcher->match($rows, [], 3, '2026-12-12', $holding);

        $this->assertSame(['sw-transfer'], array_map(static fn ($m) => $m['ynab']['id'], $r['to_move']));
        $this->assertTrue($r['to_move'][0]['ynab']['is_transfer']);
        $this->assertSame([], $r['missing']);
    }

    public function testHoldingDeletedAndOutOfToleranceAreIgnored(): void
    {
        $rows    = [$this->row(0, '2026-11-10', -2500)];
        $holding = [
            $this->tx('deleted', '2026-11-10', -2500, ['flag_color' => 'red', 'deleted' => true]),
            $this->tx('far', '2026-11-20', -2500, ['flag_color' => 'red']),
        ];

        $r = $this->matcher->match($rows, [], 3, '2026-11-29', $holding);

        $this->assertSame([], $r['to_move']);
        $this->assertCount(1, $r['missing']);
    }

    public function testCheckDateDefinesYnabOnlyPeriod(): void
    {
        // value date 27/08, operation date 31/08: the statement starts on 31/08
        $rows = [
            new StatementRow(0, 2, '2026-08-27', -500000, '', 'AFFITTO', '2026-08-31'),
            new StatementRow(1, 3, '2026-09-02', -47800, '', 'ESSELUNGA', '2026-09-02'),
        ];
        $txs = [
            $this->tx('affitto', '2026-08-27', -500000),
            $this->tx('esselunga', '2026-09-02', -47800),
            $this->tx('condominio', '2026-08-28', -200000),   // before the statement by operation date
        ];

        $r = $this->doMatch($rows, $txs, 0);

        $this->assertCount(2, $r['matched']);
        $this->assertSame([], $r['ynab_only']);
    }

    public function testYnabOnlyNeverStartsBeforeTheRequestedPeriod(): void
    {
        // the bank was asked from 12/09 (booking date): its oldest row is booked 14/09 with operation date 10/09,
        // so a YNAB transaction of 11/09 may be booked 11/09 too and simply not listed
        $rows = [
            new StatementRow(0, 2, '2026-09-14', -100000, '', 'TAMOIL', '2026-09-10'),
            new StatementRow(1, 3, '2026-09-20', 250000, '', 'SPESE'),
        ];
        $txs = [
            $this->tx('tamoil', '2026-09-10', -100000),
            $this->tx('spese', '2026-09-20', 250000),
            $this->tx('bonifico', '2026-09-11', -100000),
        ];

        $r = $this->matcher->match($rows, $txs, 3, '2026-12-10', [], '2026-09-12');
        $this->assertSame(['spese', 'tamoil'], array_column(array_column($r['matched'], 'ynab'), 'id'));
        $this->assertSame([], $r['ynab_only']);

        $r = $this->matcher->match($rows, $txs, 3, '2026-12-10');   // without a requested period: file range
        $this->assertSame(['bonifico'], array_column($r['ynab_only'], 'id'));
    }

    public function testPeriodIsCutToTheRequestedOne(): void
    {
        $rows = [
            new StatementRow(0, 2, '2026-09-14', -1000, '', 'A', '2026-09-10'),
            new StatementRow(1, 3, '2026-11-30', -1000, '', 'B', '2026-12-02'),
        ];

        $this->assertSame(['2026-09-10', '2026-12-02'], TransactionMatcher::period($rows));
        $this->assertSame(['2026-09-12', '2026-11-30'], TransactionMatcher::period($rows, '2026-09-12', '2026-11-30'));
        $this->assertSame(['2026-09-10', '2026-12-02'], TransactionMatcher::period($rows, '2026-09-01', '2026-12-31'));
    }

    public function testEitherDateCanMatch(): void
    {
        // YNAB transaction entered with the operation date, far from the value date
        $row = new StatementRow(0, 2, '2026-08-20', -1000, '', 'X', '2026-08-31');

        $r = $this->doMatch([$row], [$this->tx('a', '2026-08-31', -1000)], 0);

        $this->assertCount(1, $r['matched']);
        $this->assertSame(0, $r['matched'][0]['date_diff']);
    }

    public function testAllSectionsAreSortedNewestFirstLikeTheFile(): void
    {
        $rows = [
            $this->row(0, '2026-11-05', -1),
            $this->row(1, '2026-11-20', -2),
            $this->row(2, '2026-11-12', -3),
            $this->row(3, '2026-11-12', -4),
            $this->row(4, '2026-11-06', -10),   // matched
            $this->row(5, '2026-11-18', -11),   // matched
            $this->row(6, '2026-11-07', -20),   // to move
            $this->row(7, '2026-11-19', -21),   // to move
        ];
        $ynab = [
            $this->tx('m4', '2026-11-06', -10), $this->tx('m5', '2026-11-18', -11),
            $this->tx('o1', '2026-11-08', -99), $this->tx('o2', '2026-11-15', -98),
        ];
        $holding = [
            $this->tx('h6', '2026-11-07', -20, ['flag_color' => 'red']),
            $this->tx('h7', '2026-11-19', -21, ['flag_color' => 'red']),
        ];

        $r = $this->matcher->match($rows, $ynab, 0, '2026-11-29', $holding);

        $index = static fn (array $section) => array_map(static fn ($m) => $m['row']['index'], $section);
        $this->assertSame([1, 2, 3, 0], $index($r['missing']));   // same date: file order
        $this->assertSame([5, 4], $index($r['matched']));
        $this->assertSame([7, 6], $index($r['to_move']));
        $this->assertSame(['o2', 'o1'], array_column($r['ynab_only'], 'id'));
    }

    public function testFutureRowsAreNotInsertable(): void
    {
        $r = $this->doMatch([$this->row(0, '2026-12-05', -1000), $this->row(1, '2026-11-29', -1000)], []);

        // newest first: the future 05/12, then 29/11 (today)
        $this->assertFalse($r['missing'][0]['insertable']);
        $this->assertNotNull($r['missing'][0]['reason']);
        $this->assertTrue($r['missing'][1]['insertable']);
    }
}
