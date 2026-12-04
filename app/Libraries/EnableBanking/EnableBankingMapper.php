<?php

namespace App\Libraries\EnableBanking;

use App\Libraries\Import\StatementRow;

/**
 * Turns Enable Banking transactions into statement rows, like a parsed file.
 */
class EnableBankingMapper
{
    public function __construct(private readonly string $currency = 'EUR')
    {
    }

    /**
     * Only booked transactions in the configured currency become rows; rows are sorted by date.
     *
     * @param list<array<string, mixed>> $transactions
     *
     * @return array{0: list<StatementRow>, 1: list<string>} [rows, warnings]
     */
    public function toRows(array $transactions): array
    {
        $valid    = [];
        $warnings = [];
        $pending  = 0;

        foreach (array_values($transactions) as $i => $t) {
            $n = $i + 1;
            if (($t['status'] ?? 'BOOK') !== 'BOOK') {
                $pending++;

                continue;
            }

            $currency = (string) ($t['transaction_amount']['currency'] ?? '');
            if ($currency !== $this->currency) {
                $warnings[] = "Movimento {$n}: valuta {$currency} diversa da {$this->currency}, ignorato.";

                continue;
            }

            $milli = self::toMilli((string) ($t['transaction_amount']['amount'] ?? ''));
            $date  = self::date($t['booking_date'] ?? null) ?? self::date($t['value_date'] ?? null) ?? self::date($t['transaction_date'] ?? null);
            if ($milli === null || $date === null) {
                $warnings[] = "Movimento {$n}: importo o data non validi, ignorato.";

                continue;
            }

            // without indicator the sign of the amount is the only hint
            $indicator = $t['credit_debit_indicator'] ?? null;
            $debit     = $indicator !== null ? $indicator === 'DBIT' : $milli < 0;
            $milli     = $debit ? -abs($milli) : abs($milli);

            $party = trim((string) ($debit ? ($t['creditor']['name'] ?? '') : ($t['debtor']['name'] ?? '')));
            $info  = self::squash(implode(' ', array_map('strval', (array) ($t['remittance_information'] ?? []))));
            if ($info === '') {
                $info = self::squash((string) ($t['note'] ?? $t['bank_transaction_code']['description'] ?? ''));
            }

            $valueDate = self::date($t['value_date'] ?? null);

            $valid[] = [
                'n'     => $n,
                'date'  => $date,
                'milli' => $milli,
                'payee' => $party !== '' ? $party : $info,
                'memo'  => $party !== '' ? $info : '',
                'check' => $valueDate !== null && $valueDate !== $date ? $valueDate : null,
            ];
        }

        if ($pending > 0) {
            $warnings[] = "{$pending} movimenti non ancora contabilizzati (in attesa) ignorati: verranno importati quando la banca li contabilizza.";
        }

        // stable sort by date: the bank usually returns the newest first
        usort($valid, static fn (array $a, array $b) => [$a['date'], $a['n']] <=> [$b['date'], $b['n']]);

        $rows = [];
        foreach ($valid as $index => $v) {
            $rows[] = new StatementRow($index, $v['n'], $v['date'], $v['milli'], $v['payee'], $v['memo'], $v['check']);
        }

        return [$rows, $warnings];
    }

    /** Decimal string ("12.3", "-0.01", "1234") → milliunits, without floats. */
    public static function toMilli(string $amount): ?int
    {
        $amount = trim($amount);
        if (! preg_match('/^([+-]?)(\d+)(?:\.(\d{1,3}))?$/', $amount, $m)) {
            return null;
        }
        $milli = (int) $m[2] * 1000 + (int) str_pad($m[3] ?? '', 3, '0');

        return $m[1] === '-' ? -$milli : $milli;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
