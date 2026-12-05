<?php

namespace App\Libraries\EnableBanking;

use App\Models\BankAccountModel;
use App\Models\BankSessionModel;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Saves an Enable Banking session (from POST /sessions) and its accounts.
 * An account already known (same IBAN and currency, or same identification hash) gets the new uid and keeps its defaults.
 */
class SessionStore
{
    public function __construct(
        private readonly BankSessionModel $sessions,
        private readonly BankAccountModel $accounts,
    ) {
    }

    /**
     * @return list<array> the stored accounts of the session
     */
    public function store(array $session): array
    {
        if (empty($session['session_id']) || ! is_array($session['accounts'] ?? null)) {
            throw new InvalidArgumentException('Sessione Enable Banking non valida: mancano session_id o accounts');
        }

        $data = [
            'session_id'    => (string) $session['session_id'],
            'aspsp_name'    => mb_substr((string) ($session['aspsp']['name'] ?? 'Banca'), 0, 200),
            'aspsp_country' => substr((string) ($session['aspsp']['country'] ?? ''), 0, 2),
            'valid_until'   => self::toLocal($session['access']['valid_until'] ?? null),
            'raw_json'      => $session,
        ];

        $existing = $this->sessions->where('session_id', $data['session_id'])->first();
        if ($existing !== null) {
            $this->sessions->update($existing['id'], $data);
            $sessionId = (int) $existing['id'];
        } else {
            $sessionId = (int) $this->sessions->insert($data, true);
        }

        $stored = [];
        foreach ($session['accounts'] as $a) {
            if (empty($a['uid'])) {
                continue;
            }
            $row = self::row($a, $sessionId);

            $known = $this->findKnown($row);
            if ($known !== null) {
                $this->accounts->update($known['id'], $row);
                $stored[] = ['id' => (int) $known['id']] + $row + $known;
            } else {
                $id       = (int) $this->accounts->insert($row, true);
                $stored[] = ['id' => $id] + $row;
            }
        }

        return $stored;
    }

    /**
     * Columns of bank_accounts for an account of POST /sessions.
     * The identification hash is kept whole: its first part only names the fields hashed,
     * the same for every account identified the same way (e.g. a card and a PayPal account).
     */
    public static function row(array $a, int $sessionId): array
    {
        return [
            'bank_session_id'     => $sessionId,
            'uid'                 => (string) $a['uid'],
            'identification_hash' => isset($a['identification_hash']) ? substr((string) $a['identification_hash'], 0, 512) : null,
            'iban'                => isset($a['account_id']['iban']) ? substr((string) $a['account_id']['iban'], 0, 34) : null,
            'name'                => isset($a['name']) ? mb_substr((string) $a['name'], 0, 200) : null,
            'details'             => isset($a['details']) ? mb_substr((string) $a['details'], 0, 200) : null,
            'currency'            => isset($a['currency']) ? substr((string) $a['currency'], 0, 3) : null,
            'cash_account_type'   => isset($a['cash_account_type']) ? substr((string) $a['cash_account_type'], 0, 4) : null,
        ];
    }

    private function findKnown(array $row): ?array
    {
        $byUid = $this->accounts->where('uid', $row['uid'])->first();
        if ($byUid !== null) {
            return $byUid;
        }
        // a multicurrency account (e.g. Fineco) has one IBAN and one account per currency
        if ($row['iban'] !== null && $row['iban'] !== '') {
            $builder = $this->accounts->where('iban', $row['iban']);
            if ($row['currency'] !== null && $row['currency'] !== '') {
                $builder->groupStart()->where('currency', $row['currency'])->orWhere('currency', null)->groupEnd();
            }
            $hit = $builder->orderBy('id')->first();
            if ($hit !== null) {
                return $hit;
            }
        }
        if ($row['identification_hash'] !== null && $row['identification_hash'] !== '') {
            return $this->accounts->where('identification_hash', $row['identification_hash'])->orderBy('id')->first();
        }

        return null;
    }

    /** ISO 8601 (UTC) → local Y-m-d H:i:s. */
    private static function toLocal(mixed $iso): ?string
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
