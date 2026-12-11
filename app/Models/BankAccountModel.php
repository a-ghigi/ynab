<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Bank accounts readable through Enable Banking, with the YNAB accounts they are imported to.
 * A renewed consent gives new uids: the account is recognized by IBAN (or identification hash)
 * and keeps its defaults.
 */
class BankAccountModel extends Model
{
    protected $table         = 'bank_accounts';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'bank_session_id', 'uid', 'identification_hash', 'iban', 'name', 'details', 'currency', 'cash_account_type',
        'default_plan_id', 'default_account_id', 'default_holding_account_id', 'default_flag_red',
        'sort_order', 'hidden',
    ];
    protected array $casts = [
        'id'              => 'int',
        'bank_session_id' => 'int',
        'hidden'          => 'int-bool',
    ];

    /**
     * Accounts with their bank and consent expiry, in the order chosen by the user: visible ones first,
     * then hidden ones; accounts never ordered (just linked) go last, by bank then name.
     */
    public function listWithSession(): array
    {
        return $this->builder()
            ->select('bank_accounts.*, bank_sessions.aspsp_name, bank_sessions.valid_until')
            ->join('bank_sessions', 'bank_sessions.id = bank_accounts.bank_session_id')
            ->orderBy('bank_accounts.hidden')
            ->orderBy('bank_accounts.sort_order IS NULL', '', false)
            ->orderBy('bank_accounts.sort_order')
            ->orderBy('bank_sessions.aspsp_name')->orderBy('bank_accounts.name')->orderBy('bank_accounts.id')
            ->get()->getResultArray();
    }

    /**
     * Moves an account up ($dir < 0) or down ($dir > 0) within its list (visible or hidden).
     */
    public function move(int $id, int $dir): void
    {
        $account = $this->find($id);
        if ($account === null) {
            return;
        }
        $ids = array_map(static fn (array $a): int => (int) $a['id'], array_values(array_filter(
            $this->listWithSession(),
            static fn (array $a): bool => (bool) $a['hidden'] === (bool) $account['hidden'],
        )));
        foreach (self::reorder($ids, $id, $dir) as $i => $other) {
            $this->builder()->where('id', $other)->update(['sort_order' => $i + 1]);
        }
    }

    /** Hides or shows an account, putting it at the bottom of the list it goes to. */
    public function setHidden(int $id, bool $hidden): void
    {
        $max = $this->builder()->selectMax('sort_order', 'max')->where('hidden', (int) $hidden)->get()->getRowArray();
        $this->builder()->where('id', $id)->update(['hidden' => (int) $hidden, 'sort_order' => (int) ($max['max'] ?? 0) + 1]);
    }

    /**
     * The ids with $id swapped with its neighbour: the one above ($dir < 0) or below ($dir > 0).
     *
     * @param list<int> $ids in list order
     *
     * @return list<int>
     */
    public static function reorder(array $ids, int $id, int $dir): array
    {
        $ids = array_values($ids);
        $pos = array_search($id, $ids, true);
        if ($pos === false || $dir === 0) {
            return $ids;
        }
        $to = $pos + ($dir < 0 ? -1 : 1);
        if (! isset($ids[$to])) {
            return $ids;
        }
        [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];

        return $ids;
    }

    public function findWithSession(int $id): ?array
    {
        return $this->builder()
            ->select('bank_accounts.*, bank_sessions.aspsp_name, bank_sessions.valid_until')
            ->join('bank_sessions', 'bank_sessions.id = bank_accounts.bank_session_id')
            ->where('bank_accounts.id', $id)
            ->get()->getRowArray();
    }

    /** "Bank – name …1234" label for an account. */
    public static function label(array $account): string
    {
        $tail = ! empty($account['iban']) ? ' …' . substr((string) $account['iban'], -4) : '';
        $name = trim((string) ($account['details'] ?: $account['name'] ?: 'Conto'));

        return trim(($account['aspsp_name'] ?? '') . ' – ' . $name . $tail, ' –');
    }
}
