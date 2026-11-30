<?php

namespace App\Libraries\Import;

/**
 * One normalized movement read from a bank/card statement.
 */
final class StatementRow
{
    public ?string $importId = null;

    public function __construct(
        public readonly int $index,       // position in the parsed list (0-based)
        public readonly int $line,        // line/row number in the source file (1-based)
        public readonly string $date,     // Y-m-d
        public readonly int $amountMilli, // negative = outflow
        public readonly string $payee,
        public readonly string $memo,
    ) {
    }

    public function description(): string
    {
        return trim($this->payee . ' ' . $this->memo);
    }

    public function toArray(): array
    {
        return [
            'index'        => $this->index,
            'line'         => $this->line,
            'date'         => $this->date,
            'amount_milli' => $this->amountMilli,
            'payee'        => $this->payee,
            'memo'         => $this->memo,
            'import_id'    => $this->importId,
        ];
    }

    public static function fromArray(array $a): self
    {
        $row           = new self((int) $a['index'], (int) $a['line'], $a['date'], (int) $a['amount_milli'], $a['payee'], $a['memo']);
        $row->importId = $a['import_id'] ?? null;

        return $row;
    }

    /**
     * Assigns a deterministic import_id (max 36 chars, as required by YNAB) to each row.
     * Identical rows (same date/amount/payee/memo) get a different occurrence number.
     *
     * @param list<self> $rows
     */
    public static function assignImportIds(array $rows, string $accountId): void
    {
        $seen = [];
        foreach ($rows as $row) {
            $key        = implode('|', [$row->date, $row->amountMilli, mb_strtolower($row->payee), mb_strtolower($row->memo)]);
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            $row->importId = 'CI4:' . substr(sha1($accountId . '|' . $key . '|' . $seen[$key]), 0, 32);
        }
    }
}
