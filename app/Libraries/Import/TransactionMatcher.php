<?php

namespace App\Libraries\Import;

use DateTimeImmutable;

/**
 * Matches statement rows with YNAB transactions of the same account.
 *
 * 1. exact import_id match;
 * 2. same amount and |date difference| <= tolerance; when several pairs compete,
 *    smaller date difference wins, then the more similar description.
 *    Pairing is 1:1 and globally greedy, so legitimate duplicates are handled.
 *
 * Output (plain arrays, JSON serializable):
 *  - matched:   [{row, ynab, date_diff, method}]
 *  - missing:   [{row, insertable, reason}]
 *  - ynab_only: [ynab]   unmatched YNAB transactions dated within the file's range
 */
class TransactionMatcher
{
    /**
     * @param list<StatementRow>         $rows
     * @param list<array<string, mixed>> $ynabTransactions as returned by the API
     */
    public function match(array $rows, array $ynabTransactions, int $toleranceDays, ?string $today = null): array
    {
        $today ??= date('Y-m-d');

        $ynab = [];
        foreach ($ynabTransactions as $tx) {
            if (empty($tx['deleted'])) {
                $ynab[$tx['id']] = $tx;
            }
        }

        $rowMatch  = [];   // row index => [ynab id, date diff, method]
        $usedYnab  = [];   // ynab id => true

        // 1. import_id
        $byImportId = [];
        foreach ($ynab as $id => $tx) {
            if (! empty($tx['import_id'])) {
                $byImportId[$tx['import_id']] = $id;
            }
        }
        foreach ($rows as $row) {
            $id = $byImportId[$row->importId ?? ''] ?? null;
            if ($id !== null && ! isset($usedYnab[$id])) {
                $rowMatch[$row->index] = [$id, $this->dayDiff($row->date, $ynab[$id]['date']), 'import_id'];
                $usedYnab[$id]         = true;
            }
        }

        // 2. amount + date tolerance
        $byAmount = [];
        foreach ($ynab as $id => $tx) {
            if (! isset($usedYnab[$id])) {
                $byAmount[(int) $tx['amount']][] = $id;
            }
        }

        $pairs = [];
        foreach ($rows as $row) {
            if (isset($rowMatch[$row->index])) {
                continue;
            }
            foreach ($byAmount[$row->amountMilli] ?? [] as $id) {
                $diff = $this->dayDiff($row->date, $ynab[$id]['date']);
                if ($diff <= $toleranceDays) {
                    $pairs[] = [$diff, -$this->similarity($row, $ynab[$id]), $row->index, $id];
                }
            }
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        foreach ($pairs as [$diff, , $rowIndex, $id]) {
            if (! isset($rowMatch[$rowIndex]) && ! isset($usedYnab[$id])) {
                $rowMatch[$rowIndex] = [$id, $diff, 'amount_date'];
                $usedYnab[$id]       = true;
            }
        }

        // 3. build result
        $result = ['matched' => [], 'missing' => [], 'ynab_only' => []];

        foreach ($rows as $row) {
            if (isset($rowMatch[$row->index])) {
                [$id, $diff, $method] = $rowMatch[$row->index];
                $result['matched'][]  = [
                    'row'       => $row->toArray(),
                    'ynab'      => $this->summarize($ynab[$id]),
                    'date_diff' => $diff,
                    'method'    => $method,
                ];

                continue;
            }

            $future              = $row->date > $today;
            $result['missing'][] = [
                'row'        => $row->toArray(),
                'insertable' => ! $future,
                'reason'     => $future ? 'Data futura: YNAB non accetta transazioni con data futura' : null,
            ];
        }

        if ($rows !== []) {
            $from = min(array_map(static fn (StatementRow $r) => $r->date, $rows));
            $to   = max(array_map(static fn (StatementRow $r) => $r->date, $rows));

            foreach ($ynab as $id => $tx) {
                if (! isset($usedYnab[$id]) && $tx['date'] >= $from && $tx['date'] <= $to) {
                    $result['ynab_only'][] = $this->summarize($tx);
                }
            }
            usort($result['ynab_only'], static fn ($a, $b) => [$a['date'], $a['amount']] <=> [$b['date'], $b['amount']]);
        }

        return $result;
    }

    private function summarize(array $tx): array
    {
        return [
            'id'          => $tx['id'],
            'date'        => $tx['date'],
            'amount'      => (int) $tx['amount'],
            'payee_name'  => $tx['payee_name'] ?? null,
            'memo'        => $tx['memo'] ?? null,
            'cleared'     => $tx['cleared'] ?? null,
            'approved'    => $tx['approved'] ?? null,
            'import_id'   => $tx['import_id'] ?? null,
            'is_transfer' => ! empty($tx['transfer_account_id']),
        ];
    }

    private function dayDiff(string $a, string $b): int
    {
        return (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }

    /**
     * Description similarity in [0, 100].
     */
    private function similarity(StatementRow $row, array $tx): float
    {
        $a = $this->normalize($row->description());
        $b = $this->normalize(implode(' ', array_filter([
            $tx['payee_name'] ?? '',
            $tx['memo'] ?? '',
            $tx['import_payee_name_original'] ?? '',
        ])));

        if ($a === '' || $b === '') {
            return 0.0;
        }

        similar_text($a, $b, $percent);

        return $percent;
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^\p{L}\s]+/u', ' ', $s);  // drop digits/punctuation (card numbers, dates...)

        // similar_text is O(n^3): keep strings short
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $s)), 0, 120);
    }
}
