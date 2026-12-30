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
 *    Rows in another currency (StatementRow::isForeign) are left out: their amount on YNAB is unknown.
 * 3. rows still unmatched are paired the same way with the red-flagged transactions
 *    (transfers included) of an optional holding account (e.g. Splitwise): those are
 *    proposed to be moved to the target account instead of creating a new transaction.
 *
 * Output (plain arrays, JSON serializable):
 *  - matched:   [{row, ynab, date_diff, method}]
 *  - to_move:   [{row, ynab, date_diff}]   holding-account transactions to move
 *  - missing:   [{row, insertable, reason, duplicate}]   duplicate: {ynab, date_diff} or null, an unmatched
 *               target-account transaction that may be the same movement, dated a little beyond the tolerance
 *               (card issuers change date and description of a movement once it is booked)
 *  - ynab_only: [ynab]   unmatched target-account transactions dated within the file's range,
 *               cut to the period asked to the bank ($periodFrom/$periodTo), if any: a bank answers
 *               by booking date, so rows may carry earlier operation dates for days it never listed
 */
class TransactionMatcher
{
    public const HOLDING_FLAG = 'red';

    /** Days beyond the tolerance within which an unmatched transaction is reported as a possible duplicate. */
    public const DUPLICATE_EXTRA_DAYS = 7;

    /** Share of the transaction's words the row must contain to be a possible duplicate (see similarity()). */
    private const DUPLICATE_MIN_WORDS = 0.5;

    /**
     * @param list<StatementRow>         $rows
     * @param list<array<string, mixed>> $ynabTransactions    target account, as returned by the API
     * @param list<array<string, mixed>> $holdingTransactions holding account (only red-flagged ones are considered)
     * @param ?string                    $periodFrom          the "solo su YNAB" check never starts before this date
     * @param ?string                    $periodTo            ... nor ends after this one
     */
    public function match(
        array $rows,
        array $ynabTransactions,
        int $toleranceDays,
        ?string $today = null,
        array $holdingTransactions = [],
        ?string $periodFrom = null,
        ?string $periodTo = null,
    ): array
    {
        $today ??= date('Y-m-d');

        $ynab = $this->index($ynabTransactions, static fn (array $tx): bool => true);

        $rowMatch = [];   // row index => [ynab id, date diff, method]
        $usedYnab = [];   // ynab id => true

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
                $rowMatch[$row->index] = [$id, $this->rowDayDiff($row, $ynab[$id]['date']), 'import_id'];
                $usedYnab[$id]         = true;
            }
        }

        // 2. amount + date tolerance on the target account
        foreach ($this->pairByAmountAndDate($rows, $rowMatch, $ynab, $usedYnab, $toleranceDays) as $rowIndex => [$id, $diff]) {
            $rowMatch[$rowIndex] = [$id, $diff, 'amount_date'];
            $usedYnab[$id]       = true;
        }

        // 3. same rules on the red-flagged transactions of the holding account
        // transfers too: YNAB moves a transfer keeping it linked, the other side follows the new account
        $holding = $this->index($holdingTransactions, static fn (array $tx): bool => ($tx['flag_color'] ?? null) === self::HOLDING_FLAG);
        $usedHolding = [];
        $moveMatch   = $this->pairByAmountAndDate($rows, $rowMatch, $holding, $usedHolding, $toleranceDays);

        // 4. possible duplicates: rows about to be created that look like a transaction just out of tolerance
        $duplicates = $this->pairByAmountAndDate(
            $rows,
            $rowMatch + $moveMatch,
            $ynab,
            $usedYnab,
            $toleranceDays + self::DUPLICATE_EXTRA_DAYS,
            self::DUPLICATE_MIN_WORDS,
        );

        // 5. build result
        $result = ['matched' => [], 'to_move' => [], 'missing' => [], 'ynab_only' => []];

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

            if (isset($moveMatch[$row->index])) {
                [$id, $diff]         = $moveMatch[$row->index];
                $result['to_move'][] = [
                    'row'       => $row->toArray(),
                    'ynab'      => $this->summarize($holding[$id]),
                    'date_diff' => $diff,
                ];

                continue;
            }

            $future              = $row->date > $today;
            $result['missing'][] = [
                'row'        => $row->toArray(),
                'insertable' => ! $future,
                'reason'     => $future ? 'Data futura: YNAB non accetta transazioni con data futura' : null,
                'duplicate'  => isset($duplicates[$row->index]) ? [
                    'ynab'      => $this->summarize($ynab[$duplicates[$row->index][0]]),
                    'date_diff' => $duplicates[$row->index][1],
                ] : null,
            ];
        }

        if ($rows !== []) {
            // statement period: on the check date (e.g. operation date) when the profile has one
            [$from, $to] = self::period($rows, $periodFrom, $periodTo);

            foreach ($ynab as $id => $tx) {
                if (! isset($usedYnab[$id]) && $tx['date'] >= $from && $tx['date'] <= $to) {
                    $result['ynab_only'][] = $this->summarize($tx);
                }
            }
        }

        return self::sortResult($result);
    }

    /**
     * Statement period: dates of the rows (check date when there is one), cut to [$periodFrom, $periodTo].
     *
     * @param list<StatementRow> $rows (not empty)
     *
     * @return array{0: string, 1: string}
     */
    public static function period(array $rows, ?string $periodFrom = null, ?string $periodTo = null): array
    {
        $dates = array_map(static fn (StatementRow $r) => $r->periodDate(), $rows);
        $from  = min($dates);
        $to    = max($dates);
        if ($periodFrom !== null && $periodFrom !== '' && $periodFrom > $from) {
            $from = $periodFrom;
        }
        if ($periodTo !== null && $periodTo !== '' && $periodTo < $to) {
            $to = $periodTo;
        }

        return [$from, max($from, $to)];
    }

    /**
     * Every section newest first, like bank exports; same date → file order.
     * Public so the report can also sort runs analyzed with an older ordering.
     */
    public static function sortResult(array $result): array
    {
        foreach (['matched', 'to_move', 'missing'] as $section) {
            if (isset($result[$section])) {
                usort($result[$section], static fn ($a, $b) => self::rowOrder($a['row'], $b['row']));
            }
        }
        if (isset($result['ynab_only'])) {
            usort($result['ynab_only'], static fn ($a, $b) => [$b['date'], $a['amount']] <=> [$a['date'], $b['amount']]);
        }

        return $result;
    }

    /**
     * Non-deleted transactions accepted by $filter, keyed by id.
     */
    private function index(array $transactions, callable $filter): array
    {
        $out = [];
        foreach ($transactions as $tx) {
            if (empty($tx['deleted']) && $filter($tx)) {
                $out[$tx['id']] = $tx;
            }
        }

        return $out;
    }

    /**
     * 1:1 greedy pairing of the rows not yet in $rowMatch with the transactions not yet in $used:
     * same amount, |date diff| <= tolerance; best pairs first (date diff, then description similarity).
     * Pairs whose word similarity is below $minWords are left out.
     *
     * @return array<int, array{0: string, 1: int}> row index => [transaction id, date diff]
     */
    private function pairByAmountAndDate(array $rows, array $rowMatch, array $transactions, array $used, int $toleranceDays, float $minWords = 0.0): array
    {
        $byAmount = [];
        foreach ($transactions as $id => $tx) {
            if (! isset($used[$id])) {
                $byAmount[(int) $tx['amount']][] = $id;
            }
        }

        $pairs = [];
        foreach ($rows as $row) {
            // a foreign amount says nothing about the one on YNAB: such rows match by import_id only
            if (isset($rowMatch[$row->index]) || $row->isForeign()) {
                continue;
            }
            foreach ($byAmount[$row->amountMilli] ?? [] as $id) {
                $diff = $this->rowDayDiff($row, $transactions[$id]['date']);
                if ($diff <= $toleranceDays) {
                    [$words, $chars] = $this->similarity($row, $transactions[$id]);
                    if ($words >= $minWords) {
                        $pairs[] = [$diff, -$words, -$chars, $row->index, $id];
                    }
                }
            }
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);

        $out = [];
        foreach ($pairs as [$diff, , , $rowIndex, $id]) {
            if (! isset($out[$rowIndex]) && ! isset($used[$id])) {
                $out[$rowIndex] = [$id, $diff];
                $used[$id]      = true;
            }
        }

        return $out;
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
            'flag_color'  => $tx['flag_color'] ?? null,
        ];
    }

    /** Descending date, then position in the file. Rows as arrays (StatementRow::toArray()). */
    public static function rowOrder(array $a, array $b): int
    {
        return [$b['date'], $a['line']] <=> [$a['date'], $b['line']];
    }

    /** Smallest distance between the transaction date and any of the row's dates. */
    private function rowDayDiff(StatementRow $row, string $txDate): int
    {
        return min(array_map(fn (string $d) => $this->dayDiff($d, $txDate), $row->dates()));
    }

    private function dayDiff(string $a, string $b): int
    {
        return (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }

    /**
     * Description similarity between a statement row and a YNAB transaction:
     *  [0] share of the transaction's words (>= 3 letters) found in the row's description, in [0, 1].
     *      Bank descriptions are long ("POS CARTA ... C/O REX BAR RIMINI") while YNAB payees are short
     *      ("Il Rex"), so "how much of the payee appears in the bank text" is the meaningful measure;
     *  [1] character similarity (similar_text %), only as a last tie-breaker.
     *
     * @return array{0: float, 1: float}
     */
    private function similarity(StatementRow $row, array $tx): array
    {
        $a = $this->normalize($row->description());
        $b = $this->normalize(implode(' ', array_filter([
            $tx['payee_name'] ?? '',
            $tx['memo'] ?? '',
            $tx['import_payee_name_original'] ?? '',
        ])));

        if ($a === '' || $b === '') {
            return [0.0, 0.0];
        }

        $rowWords = array_flip(explode(' ', $a));
        $txWords  = array_values(array_unique(array_filter(explode(' ', $b), static fn ($w) => mb_strlen($w) >= 3)));
        $found    = 0;
        foreach ($txWords as $w) {
            // whole word, or contained in a longer word ("esselunga" in "esselungamilano")
            if (isset($rowWords[$w]) || str_contains($a, $w)) {
                $found++;
            }
        }
        $words = $txWords === [] ? 0.0 : $found / count($txWords);

        // similar_text is O(n^3): compare short prefixes only
        similar_text(mb_substr($a, 0, 120), mb_substr($b, 0, 120), $percent);

        return [$words, $percent];
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^\p{L}\s]+/u', ' ', $s);  // drop digits/punctuation (card numbers, dates...)

        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
