<?php

namespace App\Libraries\Splitwise;

use App\Libraries\Import\TransactionMatcher;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Turns a Splitwise expense into the YNAB transactions to create (without cleared/approved).
 *
 * P = what I paid, O = my share (what I owe); outflows are negative.
 *  - P = O:      one row on the source account, −P;
 *  - P > O > 0:  one row on the source account, −P, split into −O (uncategorized)
 *                and a −(P−O) transfer to the Splitwise account;
 *  - P > O = 0:  a −P transfer from the source account to the Splitwise account;
 *  - 0 < P < O:  −P on the source account and −(O−P) on the Splitwise account;
 *  - P = 0 < O:  −O on the Splitwise account.
 * Payments (settle up) are a transfer between the Splitwise account and the source account:
 * −amount on the source account if I paid, +amount if I received it.
 *
 * Every transaction has a red flag and memo
 * "Splitwise (id) - Me,Other - Pagato: P,others - Dovuto: O,others".
 */
class SplitwiseMapper
{
    public const FLAG = TransactionMatcher::HOLDING_FLAG;

    public function __construct(
        private readonly string $timezone = 'Europe/Rome',
        private readonly string $currency = 'EUR',
    ) {
    }

    /**
     * @param array<string, mixed>                              $expense  as returned by get_expenses
     * @param list<array{id: int, first_name: string}>          $members  members of the expense's group
     * @param array{src: string, sw: string, sw_payee: string} $accounts YNAB ids: source account, Splitwise
     *                                                                   account, transfer payee of the Splitwise account
     *
     * @return array|string|null the entry to import, a warning (expense skipped) or null (silently skipped:
     *                           deleted or not involving me)
     */
    public function map(array $expense, int $meId, array $members, array $accounts): array|string|null
    {
        if (! empty($expense['deleted_at'])) {
            return null;
        }

        $id          = (int) $expense['id'];
        $description = trim((string) ($expense['description'] ?? ''));
        $label       = "Spesa {$id} «{$description}»";

        $me     = null;
        $others = [];
        foreach ($expense['users'] ?? [] as $u) {
            if ((int) ($u['user_id'] ?? $u['user']['id'] ?? 0) === $meId) {
                $me = $u;
            } else {
                $others[] = $u;
            }
        }
        if ($me === null) {
            return null;
        }

        $paid = self::milli($me['paid_share'] ?? '0');
        $owed = self::milli($me['owed_share'] ?? '0');
        if ($paid === 0 && $owed === 0) {
            return null;
        }

        $currency = (string) ($expense['currency_code'] ?? '');
        if ($currency !== $this->currency) {
            return "{$label} in {$currency} ignorata: si importano solo le spese in {$this->currency}";
        }
        if ($paid < 0 || $owed < 0) {
            return "{$label} ignorata: importi negativi non gestiti";
        }

        try {
            $date = (new DateTimeImmutable((string) $expense['date']))
                ->setTimezone(new DateTimeZone($this->timezone))
                ->format('Y-m-d');
        } catch (Exception) {
            return "{$label} ignorata: data non valida";
        }

        $othersPaid = array_sum(array_map(static fn (array $u): int => self::milli($u['paid_share'] ?? '0'), $others));
        $othersOwed = array_sum(array_map(static fn (array $u): int => self::milli($u['owed_share'] ?? '0'), $others));

        $memo = sprintf(
            'Splitwise (%d) - %s,%s - Pagato: %s,%s - Dovuto: %s,%s',
            $id,
            self::myName($me, $members, $meId),
            self::otherName($members, $meId),
            self::amount($paid),
            self::amount($othersPaid),
            self::amount($owed),
            self::amount($othersOwed),
        );
        $memo  = mb_substr($memo, 0, 500);
        $payee = $description !== '' ? mb_substr($description, 0, 200) : null;

        $importId = 'SW:' . $id;
        $row      = static fn (string $account, int $amount, string $importId): array => [
            'account_id' => $account,
            'date'       => $date,
            'amount'     => $amount,
            'payee_name' => $payee,
            'memo'       => $memo,
            'flag_color' => self::FLAG,
            'import_id'  => $importId,
        ];
        $transfer = static fn (int $amount): array => ['payee_id' => $accounts['sw_payee'], 'payee_name' => null]
            + $row($accounts['src'], $amount, $importId);

        if (! empty($expense['payment'])) {
            // settle up: I paid (src → sw) or I received the money (sw → src)
            [$kind, $transactions] = ['payment', [$transfer($paid > 0 ? -$paid : $owed)]];
        } elseif ($paid === $owed) {
            [$kind, $transactions] = ['src', [$row($accounts['src'], -$paid, $importId)]];
        } elseif ($paid > $owed && $owed === 0) {
            [$kind, $transactions] = ['transfer', [$transfer(-$paid)]];
        } elseif ($paid > $owed) {
            $split                 = $row($accounts['src'], -$paid, $importId) + ['category_id' => null];
            $split['subtransactions'] = [
                ['amount' => -$owed, 'memo' => $memo, 'category_id' => null],
                ['amount' => -($paid - $owed), 'memo' => $memo, 'payee_id' => $accounts['sw_payee']],
            ];
            [$kind, $transactions] = ['split', [$split]];
        } elseif ($paid > 0) {
            [$kind, $transactions] = ['two', [
                $row($accounts['src'], -$paid, $importId),
                $row($accounts['sw'], -($owed - $paid), $importId . ':sw'),
            ]];
        } else {
            [$kind, $transactions] = ['sw', [$row($accounts['sw'], -$owed, $importId)]];
        }

        return [
            'expense_id'   => $id,
            'date'         => $date,
            'description'  => $description,
            'memo'         => $memo,
            'kind'         => $kind,
            'cost'         => self::milli($expense['cost'] ?? '0'),
            'paid'         => $paid,
            'owed'         => $owed,
            'transactions' => $transactions,
        ];
    }

    /** "23.20" → 23200 milliunits. */
    public static function milli(mixed $decimal): int
    {
        return (int) round((float) $decimal * 1000);
    }

    /** Milliunits as in the memo: dot separator, at least one decimal ("23.2", "0.0", "10.25"). */
    public static function amount(int $milli): string
    {
        $s = rtrim(number_format($milli / 1000, 2, '.', ''), '0');

        return str_ends_with($s, '.') ? $s . '0' : $s;
    }

    private static function myName(array $me, array $members, int $meId): string
    {
        foreach ($members as $m) {
            if ($m['id'] === $meId && $m['first_name'] !== '') {
                return $m['first_name'];
            }
        }

        return (string) ($me['user']['first_name'] ?? 'io');
    }

    /** The other member's name in a two-member group, otherwise "altri". */
    private static function otherName(array $members, int $meId): string
    {
        $others = array_values(array_filter($members, static fn (array $m): bool => $m['id'] !== $meId));

        return count($others) === 1 && $others[0]['first_name'] !== '' ? $others[0]['first_name'] : 'altri';
    }
}
