<?php

namespace App\Models;

use App\Models\Concerns\UserOrdered;
use CodeIgniter\Model;

/**
 * Bank accounts readable through Enable Banking, with the YNAB accounts they are imported to.
 * A renewed consent gives new uids: the account is recognized by IBAN (or identification hash)
 * and keeps its defaults.
 */
class BankAccountModel extends Model
{
    use UserOrdered;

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

    public function listOrdered(): array
    {
        return $this->listWithSession();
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
