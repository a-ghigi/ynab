<?php

namespace Tests\Unit;

use App\Libraries\Splitwise\SplitwiseImportService;
use App\Libraries\Splitwise\SplitwiseMapper;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SplitwiseMapperTest extends CIUnitTestCase
{
    private const ME    = 10;
    private const OTHER = 20;
    private const THIRD = 30;

    private const ACCOUNTS = ['src' => 'src-id', 'sw' => 'sw-id', 'sw_payee' => 'sw-payee'];

    private SplitwiseMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new SplitwiseMapper('Europe/Rome', 'EUR');
    }

    private static function members(bool $three = false): array
    {
        $m = [['id' => self::ME, 'first_name' => 'Angelo'], ['id' => self::OTHER, 'first_name' => 'Michela']];
        if ($three) {
            $m[] = ['id' => self::THIRD, 'first_name' => 'Luca'];
        }

        return $m;
    }

    /** @param array<int, array{0: string, 1: string}> $shares user id => [paid, owed] */
    private static function expense(array $shares, array $extra = []): array
    {
        $users = [];
        foreach ($shares as $id => [$paid, $owed]) {
            $users[] = ['user_id' => $id, 'user' => ['id' => $id, 'first_name' => 'U' . $id], 'paid_share' => $paid, 'owed_share' => $owed];
        }

        return $extra + [
            'id'            => 4810095299,
            'description'   => 'Supermercato',
            'cost'          => '23.2',
            'currency_code' => 'EUR',
            'date'          => '2026-11-27T23:30:00Z',
            'payment'       => false,
            'deleted_at'    => null,
            'users'         => $users,
        ];
    }

    private function map(array $expense, bool $three = false): array|string|null
    {
        return $this->mapper->map($expense, self::ME, self::members($three), self::ACCOUNTS);
    }

    public function testPaidMoreThanShareCreatesSplitWithTransfer(): void
    {
        $e = $this->map(self::expense([self::ME => ['23.2', '13.7'], self::OTHER => ['0.0', '9.5']]));

        $memo = 'Splitwise (4810095299) - Angelo,Michela - Pagato: 23.2,0.0 - Dovuto: 13.7,9.5';
        $this->assertSame('split', $e['kind']);
        $this->assertSame($memo, $e['memo']);
        $this->assertSame('2026-11-28', $e['date']);   // UTC evening → next day in Rome
        $this->assertCount(1, $e['transactions']);

        $tx = $e['transactions'][0];
        $this->assertSame('src-id', $tx['account_id']);
        $this->assertSame(-23200, $tx['amount']);
        $this->assertSame('Supermercato', $tx['payee_name']);
        $this->assertSame('red', $tx['flag_color']);
        $this->assertSame('SW:4810095299', $tx['import_id']);
        $this->assertNull($tx['category_id']);
        $this->assertSame([
            ['amount' => -13700, 'memo' => $memo, 'category_id' => null],
            ['amount' => -9500, 'memo' => $memo, 'payee_id' => 'sw-payee'],
        ], $tx['subtransactions']);
        $this->assertSame(-23200, array_sum(array_column($tx['subtransactions'], 'amount')));
    }

    public function testPaidAllAndOwedAllIsSingleSourceRow(): void
    {
        $e = $this->map(self::expense([self::ME => ['50.0', '50.0'], self::OTHER => ['0', '0']], ['cost' => '50.0']));

        $this->assertSame('src', $e['kind']);
        $this->assertCount(1, $e['transactions']);
        $this->assertSame(-50000, $e['transactions'][0]['amount']);
        $this->assertSame('src-id', $e['transactions'][0]['account_id']);
        $this->assertArrayNotHasKey('subtransactions', $e['transactions'][0]);
    }

    public function testPaidLessThanShareCreatesTwoRows(): void
    {
        $e = $this->map(self::expense([self::ME => ['10.0', '15.0'], self::OTHER => ['20.0', '15.0']], ['cost' => '30.0']));

        $this->assertSame('two', $e['kind']);
        [$src, $sw] = $e['transactions'];
        $this->assertSame(['src-id', -10000, 'SW:4810095299'], [$src['account_id'], $src['amount'], $src['import_id']]);
        $this->assertSame(['sw-id', -5000, 'SW:4810095299:sw'], [$sw['account_id'], $sw['amount'], $sw['import_id']]);
        $this->assertSame('red', $sw['flag_color']);
        $this->assertSame($src['memo'], $sw['memo']);
        $this->assertSame('Supermercato', $sw['payee_name']);
    }

    public function testNotPaidCreatesSplitwiseRow(): void
    {
        $e = $this->map(self::expense([self::ME => ['0.0', '9.5'], self::OTHER => ['23.2', '13.7']]));

        $this->assertSame('sw', $e['kind']);
        $this->assertCount(1, $e['transactions']);
        $this->assertSame(['sw-id', -9500, 'SW:4810095299'], [$e['transactions'][0]['account_id'], $e['transactions'][0]['amount'], $e['transactions'][0]['import_id']]);
    }

    public function testPaidForOthersOnlyIsTransfer(): void
    {
        $e = $this->map(self::expense([self::ME => ['20.0', '0.0'], self::OTHER => ['0.0', '20.0']], ['cost' => '20.0']));

        $this->assertSame('transfer', $e['kind']);
        $tx = $e['transactions'][0];
        $this->assertSame(['src-id', -20000, 'sw-payee'], [$tx['account_id'], $tx['amount'], $tx['payee_id']]);
        $this->assertNull($tx['payee_name']);
    }

    public function testPaymentsAreTransfersInBothDirections(): void
    {
        $received = $this->map(self::expense([self::ME => ['0.0', '30.0'], self::OTHER => ['30.0', '0.0']], ['payment' => true, 'cost' => '30.0']));
        $this->assertSame('payment', $received['kind']);
        $this->assertSame(['src-id', 30000, 'sw-payee', 'red'], [$received['transactions'][0]['account_id'], $received['transactions'][0]['amount'], $received['transactions'][0]['payee_id'], $received['transactions'][0]['flag_color']]);

        $paid = $this->map(self::expense([self::ME => ['30.0', '0.0'], self::OTHER => ['0.0', '30.0']], ['payment' => true, 'cost' => '30.0']));
        $this->assertSame(-30000, $paid['transactions'][0]['amount']);
    }

    public function testMemoWithMoreMembersSumsTheOthers(): void
    {
        $e = $this->map(self::expense([
            self::ME    => ['30.0', '10.0'],
            self::OTHER => ['0.0', '10.0'],
            self::THIRD => ['0.0', '10.0'],
        ], ['cost' => '30.0']), true);

        $this->assertSame('Splitwise (4810095299) - Angelo,altri - Pagato: 30.0,0.0 - Dovuto: 10.0,20.0', $e['memo']);
    }

    public function testAmountFormat(): void
    {
        $this->assertSame('23.2', SplitwiseMapper::amount(23200));
        $this->assertSame('0.0', SplitwiseMapper::amount(0));
        $this->assertSame('10.25', SplitwiseMapper::amount(10250));
        $this->assertSame('10.0', SplitwiseMapper::amount(10000));
        $this->assertSame(13700, SplitwiseMapper::milli('13.70'));
    }

    public function testSkippedExpenses(): void
    {
        $shares = [self::ME => ['10.0', '5.0'], self::OTHER => ['0.0', '5.0']];

        $this->assertNull($this->map(self::expense($shares, ['deleted_at' => '2026-11-28T10:00:00Z'])));
        $this->assertNull($this->map(self::expense([self::ME => ['0.0', '0.0'], self::OTHER => ['10.0', '10.0']])));
        $this->assertNull($this->map(self::expense([self::OTHER => ['10.0', '10.0']])));
        $this->assertStringContainsString('USD', $this->map(self::expense($shares, ['currency_code' => 'USD'])));
    }

    public function testClassifyFindsExpensesByImportIdOrMemo(): void
    {
        $entry = static fn (int $id, string $date) => ['expense_id' => $id, 'date' => $date, 'transactions' => []];
        $txs   = [
            ['id' => 'a', 'account_id' => 'src-id', 'date' => '2026-11-01', 'amount' => -1000, 'import_id' => 'SW:1', 'memo' => null],
            ['id' => 'b', 'account_id' => 'sw-id', 'date' => '2026-11-02', 'amount' => -1000, 'import_id' => null, 'memo' => 'Splitwise (2) - Angelo,Michela'],
            ['id' => 'c', 'account_id' => 'sw-id', 'date' => '2026-11-03', 'amount' => -1000, 'import_id' => 'SW:3:sw', 'memo' => null],
            ['id' => 'd', 'account_id' => 'src-id', 'date' => '2026-11-04', 'amount' => -1000, 'import_id' => 'SW:4', 'memo' => null, 'deleted' => true],
            ['id' => 'e', 'account_id' => 'src-id', 'date' => '2026-11-06', 'amount' => -1000, 'import_id' => null, 'memo' => null,
                'subtransactions' => [['amount' => -1000, 'memo' => 'Splitwise (6) - a,b']]],
        ];

        $r = SplitwiseImportService::classify(
            [$entry(1, '2026-11-01'), $entry(2, '2026-11-02'), $entry(3, '2026-11-03'), $entry(4, '2026-11-04'), $entry(5, '2026-12-05'), $entry(6, '2026-11-06')],
            $txs,
            '2026-12-01',
        );

        $this->assertSame([6, 3, 2, 1], array_column($r['present'], 'expense_id'));
        $this->assertSame([5, 4], array_column($r['missing'], 'expense_id'));
        $this->assertFalse($r['missing'][0]['insertable']);
        $this->assertTrue($r['missing'][1]['insertable']);
        $this->assertSame(['expenses' => 6, 'missing' => 2, 'present' => 4], $r['summary']);
    }
}
