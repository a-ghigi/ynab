<?php

namespace Tests\Unit;

use App\Libraries\EnableBanking\EnableBankingMapper;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class EnableBankingMapperTest extends CIUnitTestCase
{
    private static function tx(array $over = []): array
    {
        // amounts are merged, other keys replaced
        if (isset($over['transaction_amount'])) {
            $over['transaction_amount'] += ['currency' => 'EUR', 'amount' => '12.30'];
        }

        return array_replace([
            'transaction_amount'     => ['currency' => 'EUR', 'amount' => '12.30'],
            'credit_debit_indicator' => 'DBIT',
            'status'                 => 'BOOK',
            'booking_date'           => '2026-11-10',
            'value_date'             => '2026-11-10',
            'creditor'               => ['name' => 'ESSELUNGA'],
            'debtor'                 => ['name' => 'ROSSI MARIO'],
            'remittance_information' => ['PAGAMENTO POS', '  CARTA 1234 '],
        ], $over);
    }

    public function testToMilli(): void
    {
        $this->assertSame(12300, EnableBankingMapper::toMilli('12.3'));
        $this->assertSame(10, EnableBankingMapper::toMilli('0.01'));
        $this->assertSame(1234000, EnableBankingMapper::toMilli('1234'));
        $this->assertSame(-5500, EnableBankingMapper::toMilli('-5.50'));
        $this->assertNull(EnableBankingMapper::toMilli('1,50'));
        $this->assertNull(EnableBankingMapper::toMilli(''));
    }

    public function testDebitUsesCreditorAndCreditUsesDebtor(): void
    {
        [$rows, $warnings] = (new EnableBankingMapper())->toRows([
            self::tx(),
            self::tx(['credit_debit_indicator' => 'CRDT', 'transaction_amount' => ['amount' => '1500.00'], 'remittance_information' => ['STIPENDIO']]),
        ]);

        $this->assertSame([], $warnings);
        $this->assertSame(-12300, $rows[0]->amountMilli);
        $this->assertSame('ESSELUNGA', $rows[0]->payee);
        $this->assertSame('PAGAMENTO POS CARTA 1234', $rows[0]->memo);
        $this->assertSame(1500000, $rows[1]->amountMilli);
        $this->assertSame('ROSSI MARIO', $rows[1]->payee);
        $this->assertSame('STIPENDIO', $rows[1]->memo);
    }

    public function testWithoutPartyTheRemittanceIsThePayee(): void
    {
        $tx = self::tx();
        unset($tx['creditor']);
        [$rows] = (new EnableBankingMapper())->toRows([$tx]);

        $this->assertSame('PAGAMENTO POS CARTA 1234', $rows[0]->payee);
        $this->assertSame('', $rows[0]->memo);
    }

    public function testSignWithoutIndicator(): void
    {
        $tx = self::tx(['transaction_amount' => ['amount' => '-7.00']]);
        unset($tx['credit_debit_indicator']);
        [$rows] = (new EnableBankingMapper())->toRows([$tx]);

        $this->assertSame(-7000, $rows[0]->amountMilli);
        $this->assertSame('ESSELUNGA', $rows[0]->payee);
    }

    public function testSkipsPendingAndSortsByDate(): void
    {
        [$rows, $warnings] = (new EnableBankingMapper())->toRows([
            self::tx(['booking_date' => '2026-11-12', 'value_date' => '2026-11-11']),
            self::tx(['status' => 'PDNG']),
            self::tx(['transaction_amount' => ['currency' => '']]),
            self::tx(['booking_date' => '2026-11-01', 'value_date' => '2026-11-01']),
        ]);

        $this->assertCount(2, $rows);
        $this->assertSame(['2026-11-01', '2026-11-12'], [$rows[0]->date, $rows[1]->date]);
        $this->assertSame([0, 1], [$rows[0]->index, $rows[1]->index]);
        $this->assertSame([4, 1], [$rows[0]->line, $rows[1]->line]);
        $this->assertNull($rows[0]->checkDate);
        $this->assertSame('2026-11-11', $rows[1]->checkDate);
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('valuta mancante', $warnings[0]);
        $this->assertStringContainsString('1 movimenti non ancora contabilizzati', $warnings[1]);
    }

    public function testOtherCurrencyBecomesAForeignRow(): void
    {
        // PayPal: a USD payment, without exchange rate nor the amount charged in EUR
        [$rows, $warnings] = (new EnableBankingMapper())->toRows([
            self::tx(['transaction_amount' => ['currency' => 'USD', 'amount' => '1064.42'], 'creditor' => ['name' => 'Axosoft, LLC'], 'remittance_information' => []]),
            self::tx(),
        ]);

        $this->assertSame([], $warnings);
        $this->assertTrue($rows[0]->isForeign());
        $this->assertSame('USD', $rows[0]->currency);
        $this->assertSame(-1064420, $rows[0]->amountMilli);
        $this->assertSame('Axosoft, LLC', $rows[0]->payee);
        $this->assertSame('1.064,42 USD', $rows[0]->memo);
        $this->assertFalse($rows[1]->isForeign());
        $this->assertSame('PAGAMENTO POS CARTA 1234', $rows[1]->memo);
    }

    public function testFallsBackToValueDate(): void
    {
        $tx = self::tx(['value_date' => '2026-11-09']);
        unset($tx['booking_date']);
        [$rows] = (new EnableBankingMapper())->toRows([$tx]);

        $this->assertSame('2026-11-09', $rows[0]->date);
        $this->assertNull($rows[0]->checkDate);
    }
}
