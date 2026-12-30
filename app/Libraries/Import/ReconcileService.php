<?php

namespace App\Libraries\Import;

use App\Libraries\EnableBanking\EnableBankingClient;
use App\Libraries\EnableBanking\EnableBankingMapper;
use App\Libraries\Ynab\YnabClient;
use App\Models\BankAccountModel;
use App\Models\ImportRunModel;
use Config\Ynab as YnabConfig;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

/**
 * Orchestrates: parse statement (or read the bank through Enable Banking) → fetch YNAB transactions → match → persist run → commit.
 * Used both by HTML controllers and by the JSON API.
 */
class ReconcileService
{
    public function __construct(
        private readonly YnabClient $ynab,
        private readonly StatementParser $parser,
        private readonly TransactionMatcher $matcher,
        private readonly ImportRunModel $runs,
        private readonly YnabConfig $config,
        private readonly ?EnableBankingClient $bank = null,
        private readonly ?EnableBankingMapper $bankMapper = null,
    ) {
    }

    /**
     * @return array the stored run (with decoded rows_json/result_json)
     */
    public function analyze(
        array $profile,
        string $filePath,
        string $originalName,
        string $planId,
        string $accountId,
        int $toleranceDays,
        ?string $holdingAccountId = null,
        bool $flagRed = false,
    ): array {
        [$account, $holding] = $this->resolveAccounts($planId, $accountId, $holdingAccountId, $toleranceDays);

        $parsed = $this->parser->parse($filePath, pathinfo($originalName, PATHINFO_EXTENSION), $profile);
        if ($parsed->rows === []) {
            throw new InvalidArgumentException(
                'Nessun movimento valido trovato nel file. ' . implode(' ', array_slice($parsed->warnings, 0, 5)),
            );
        }

        return $this->analyzeRows($parsed->rows, $parsed->warnings, $planId, $account, $holding, $toleranceDays, $flagRed, [
            'source'     => ImportRunModel::SOURCE_FILE,
            'profile_id' => $profile['id'] ?? null,
            'filename'   => mb_substr($originalName, 0, 255),
        ]);
    }

    /**
     * Same as analyze(), with the movements read from a bank account through Enable Banking.
     *
     * @param array $bankAccount row of BankAccountModel::findWithSession()
     *
     * @return array the stored run
     */
    public function analyzeBank(
        array $bankAccount,
        string $dateFrom,
        ?string $dateTo,
        string $planId,
        string $accountId,
        int $toleranceDays,
        ?string $holdingAccountId = null,
        bool $flagRed = false,
    ): array {
        if ($this->bank === null || $this->bankMapper === null) {
            throw new InvalidArgumentException('Import da banca non disponibile');
        }
        if (! self::isDate($dateFrom) || ($dateTo !== null && $dateTo !== '' && ! self::isDate($dateTo))) {
            throw new InvalidArgumentException('Date non valide (formato AAAA-MM-GG)');
        }
        $dateTo = $dateTo === '' ? null : $dateTo;
        if ($dateTo !== null && $dateTo < $dateFrom) {
            throw new InvalidArgumentException('La data finale è precedente a quella iniziale');
        }

        [$account, $holding] = $this->resolveAccounts($planId, $accountId, $holdingAccountId, $toleranceDays);

        // cards: Fineco answers only the month of date_from, so the period is read month by month
        $transactions = ($bankAccount['cash_account_type'] ?? null) === 'CARD'
            ? $this->bank->getTransactionsByMonth($bankAccount['uid'], $dateFrom, $dateTo)
            : $this->bank->getTransactions($bankAccount['uid'], $dateFrom, $dateTo);
        [$rows, $warnings] = $this->bankMapper->toRows($transactions);
        if ($rows === []) {
            // nothing at all: some banks (Fineco cards) answer an empty list, not an error, when date_from is too far back
            $hint = $warnings === []
                ? ['Alcune banche (es. Fineco per le carte) restituiscono un elenco vuoto se la data iniziale è troppo lontana: riprovare con una data più recente.']
                : array_slice($warnings, 0, 5);

            throw new InvalidArgumentException('Nessun movimento contabilizzato dalla banca nel periodo. ' . implode(' ', $hint));
        }

        return $this->analyzeRows($rows, $warnings, $planId, $account, $holding, $toleranceDays, $flagRed, [
            'source'     => ImportRunModel::SOURCE_BANK,
            'profile_id'      => null,
            'bank_account_id' => (int) $bankAccount['id'],
            'filename'   => mb_substr(BankAccountModel::label($bankAccount), 0, 255),
        ], $dateFrom, $dateTo);
    }

    /**
     * @return array{0: array, 1: ?array} [target account, holding account]
     */
    private function resolveAccounts(string $planId, string $accountId, ?string $holdingAccountId, int $toleranceDays): array
    {
        if ($toleranceDays < 0 || $toleranceDays > 30) {
            throw new InvalidArgumentException('La tolleranza deve essere tra 0 e 30 giorni');
        }

        $account = $this->ynab->findAccount($planId, $accountId);
        if ($account === null) {
            throw new InvalidArgumentException('Account YNAB non trovato nel plan selezionato');
        }

        $holding = null;
        if ($holdingAccountId !== null && $holdingAccountId !== '') {
            if ($holdingAccountId === $accountId) {
                throw new InvalidArgumentException("L'account di appoggio deve essere diverso dall'account di destinazione");
            }
            $holding = $this->ynab->findAccount($planId, $holdingAccountId);
            if ($holding === null) {
                throw new InvalidArgumentException('Account di appoggio non trovato nel plan selezionato');
            }
        }

        return [$account, $holding];
    }

    /**
     * Matches the rows with YNAB and stores the run.
     *
     * @param list<StatementRow> $rows
     * @param list<string>       $warnings
     * @param array              $meta     source, profile_id, filename
     * @param ?string            $periodFrom period asked to the bank: the rows' operation dates may start
     *                                       earlier, but the bank listed nothing booked before it
     * @param ?string            $periodTo   end of the period asked to the bank
     */
    private function analyzeRows(
        array $rows,
        array $warnings,
        string $planId,
        array $account,
        ?array $holding,
        int $toleranceDays,
        bool $flagRed,
        array $meta,
        ?string $periodFrom = null,
        ?string $periodTo = null,
    ): array {
        StatementRow::assignImportIds($rows, $account['id']);

        // the run's period is the one used for the "solo su YNAB" check (refresh() reads it back)
        [$dateFrom, $dateTo] = TransactionMatcher::period($rows, $periodFrom, $periodTo);

        $result             = $this->reconcile($rows, $planId, $account['id'], $holding['id'] ?? null, $toleranceDays, $dateFrom, $dateTo);
        $result['warnings'] = $warnings;
        $result['commits']  = [];
        // created transactions get the red flag, to be moved later from a holding account
        $result['flag_red'] = $flagRed;

        $data = $meta + [
            'plan_id'        => $planId,
            'account_id'     => $account['id'],
            'account_name'   => $account['name'],
            'holding_account_id'   => $holding['id'] ?? null,
            'holding_account_name' => $holding['name'] ?? null,
            'date_from'      => $dateFrom,
            'date_to'        => $dateTo,
            'tolerance_days' => $toleranceDays,
            'rows_json'      => array_map(static fn (StatementRow $r) => $r->toArray(), $rows),
            'result_json'    => $result,
            'status'         => ImportRunModel::STATUS_ANALYZED,
            'created_count'  => 0,
        ];

        $id = $this->runs->insert($data, true);

        return ['id' => (int) $id] + $data;
    }

    private static function isDate(string $date): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $d !== false && $d->format('Y-m-d') === $date;
    }

    /**
     * Re-reads YNAB and recomputes the report of a run from its stored statement rows,
     * e.g. after changes made directly on YNAB. Also allowed on confirmed runs: the run
     * goes back to "analyzed" so more rows can be confirmed; the confirmation history
     * is kept (duplicates are prevented by import_id anyway).
     *
     * @return array the updated run
     */
    public function refresh(int $runId): array
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            throw new InvalidArgumentException('Import non trovato');
        }
        if (($run['source'] ?? ImportRunModel::SOURCE_FILE) === ImportRunModel::SOURCE_SPLITWISE) {
            throw new InvalidArgumentException('Import Splitwise: va gestito dalla pagina Splitwise');
        }

        $rows = array_map(static fn (array $r) => StatementRow::fromArray($r), $run['rows_json'] ?? []);
        if ($rows === []) {
            throw new InvalidArgumentException('Questo import non contiene movimenti');
        }

        $previous = $run['result_json'] ?? [];
        $result   = $this->reconcile(
            $rows,
            $run['plan_id'],
            $run['account_id'],
            $run['holding_account_id'] ?? null,
            (int) $run['tolerance_days'],
            $run['date_from'] ?? null,
            $run['date_to'] ?? null,
        );

        $result['warnings']     = $previous['warnings'] ?? [];
        $result['flag_red']     = (bool) ($previous['flag_red'] ?? false);
        $result['commits']      = self::commitsOf($previous);
        $result['refreshed_at'] = date('Y-m-d H:i:s');

        $data = [
            'status'      => ImportRunModel::STATUS_ANALYZED,
            'result_json' => $result,
        ];
        $this->runs->update($runId, $data);

        return $data + $run;
    }

    /**
     * Confirmations of a run, oldest first. Runs confirmed before the history existed
     * stored a single `commit` entry.
     */
    public static function commitsOf(array $result): array
    {
        if (isset($result['commits'])) {
            return $result['commits'];
        }

        return isset($result['commit']) ? [$result['commit']] : [];
    }

    /**
     * Reads the YNAB transactions around the statement dates and matches them with the rows.
     *
     * @param list<StatementRow> $rows (with import ids)
     */
    private function reconcile(
        array $rows,
        string $planId,
        string $accountId,
        ?string $holdingAccountId,
        int $toleranceDays,
        ?string $periodFrom = null,
        ?string $periodTo = null,
    ): array
    {
        // fetch window covers every date of the file (main and check date) ± tolerance
        $dates = [];
        foreach ($rows as $row) {
            array_push($dates, ...$row->dates());
        }
        $since = $this->shiftDate(min($dates), -$toleranceDays);
        $until = $this->shiftDate(max($dates), $toleranceDays);

        // wider on the target account, to find possible duplicates just out of tolerance
        $transactions = $this->ynab->getTransactions(
            $planId,
            $accountId,
            $this->shiftDate($since, -TransactionMatcher::DUPLICATE_EXTRA_DAYS),
            $this->shiftDate($until, TransactionMatcher::DUPLICATE_EXTRA_DAYS),
        );
        // a transfer with the target account cannot be moved there: it would transfer to itself
        $holdingTxs   = $holdingAccountId !== null && $holdingAccountId !== ''
            ? array_values(array_filter(
                $this->ynab->getTransactions($planId, $holdingAccountId, $since, $until),
                static fn (array $tx): bool => ($tx['transfer_account_id'] ?? null) !== $accountId,
            ))
            : [];

        $result            = $this->matcher->match($rows, $transactions, $toleranceDays, null, $holdingTxs, $periodFrom, $periodTo);
        $result['summary'] = [
            'rows'      => count($rows),
            'matched'   => count($result['matched']),
            'to_move'   => count($result['to_move']),
            'missing'   => count($result['missing']),
            'ynab_only' => count($result['ynab_only']),
        ];

        return $result;
    }

    /**
     * Applies the user's choices of a run on YNAB:
     *  - moves the selected holding-account transactions to the target account (account_id changes and the
     *    red flag is removed; it is also marked cleared and approved, since the bank statement confirms it);
     *  - marks as cleared and approved the selected transactions already matched in the target account;
     *  - creates the selected missing rows.
     * Every step is idempotent, so a retry after a partial failure is safe.
     *
     * @param list<int> $rowIndexes   missing rows to create (StatementRow::$index)
     * @param list<int> $moveIndexes  rows whose matched holding-account transaction must be moved
     * @param list<int> $clearIndexes rows whose matched transaction must be marked cleared and approved
     * @param array<int|string, string> $amounts amount in the account's currency, by row index, of the rows in
     *                                            another currency, as typed (see typedAmount): the sign is the row's
     */
    public function commit(int $runId, array $rowIndexes, array $moveIndexes = [], array $clearIndexes = [], array $amounts = []): array
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            throw new InvalidArgumentException('Import non trovato');
        }
        if (($run['source'] ?? ImportRunModel::SOURCE_FILE) === ImportRunModel::SOURCE_SPLITWISE) {
            throw new InvalidArgumentException('Import Splitwise: va gestito dalla pagina Splitwise');
        }
        if ($run['status'] !== ImportRunModel::STATUS_ANALYZED) {
            throw new DomainException('Questo import è già stato confermato: rieseguire l\'analisi del file');
        }

        $wanted  = array_flip(array_map('intval', $rowIndexes));
        $payload = [];
        $skipped = [];

        foreach ($run['result_json']['missing'] ?? [] as $missing) {
            $row = $missing['row'];
            if (! isset($wanted[$row['index']])) {
                continue;
            }
            if (empty($missing['insertable'])) {
                $skipped[] = $row['index'];

                continue;
            }
            $amount = null;
            if (! empty($row['currency'])) {
                // checked before anything is sent: a missing amount must not leave a half-applied commit
                $amount = self::typedAmount((string) ($amounts[$row['index']] ?? ''));
                if ($amount === null) {
                    helper('money');

                    throw new InvalidArgumentException(sprintf(
                        "Inserire l'importo in EUR di %s del %s (%s %s), con virgola o punto per i decimali (es. 62,94)",
                        $row['payee'] !== '' ? $row['payee'] : 'movimento',
                        date_it($row['date']),
                        milli(abs((int) $row['amount_milli'])),
                        $row['currency'],
                    ));
                }
                $amount = (int) $row['amount_milli'] < 0 ? -$amount : $amount;
            }
            $payload[] = $this->toYnabTransaction($row, $run['account_id'], (bool) ($run['result_json']['flag_red'] ?? false), $amount);
        }

        $wantedMoves = array_flip(array_map('intval', $moveIndexes));
        $moves       = [];
        foreach ($run['result_json']['to_move'] ?? [] as $move) {
            if (isset($wantedMoves[$move['row']['index']])) {
                // the red flag marked it as waiting for the bank movement: found, so it goes
                $patch = ['id' => $move['ynab']['id'], 'account_id' => $run['account_id'], 'flag_color' => null];
                $moves[] = $patch + self::statusChanges($move['ynab']);
            }
        }

        $wantedClears = array_flip(array_map('intval', $clearIndexes));
        $clears       = [];
        foreach ($run['result_json']['matched'] ?? [] as $match) {
            $changes = self::statusChanges($match['ynab']);
            if (isset($wantedClears[$match['row']['index']]) && $changes !== []) {
                $clears[] = ['id' => $match['ynab']['id']] + $changes;
            }
        }

        if ($payload === [] && $moves === [] && $clears === []) {
            throw new InvalidArgumentException('Nessun movimento selezionato da inserire, spostare o marcare cleared e approvato');
        }

        // 1. moves: PATCH only id + account_id + flag (+ cleared/approved), then check YNAB really applied them
        [$movedIds, $moveFailed] = $this->patch($run['plan_id'], $moves);

        // 2. clears: PATCH only id + cleared/approved, then check the new status
        [$clearedIds, $clearFailed] = $this->patch($run['plan_id'], $clears);

        // 3. creations; without import_id where YNAB would merge them into a transaction entered by hand
        $payload    = $this->unlinkMergeable($run['plan_id'], $run['account_id'], $payload);
        $unlinked   = count(array_filter($payload, static fn (array $tx): bool => $tx['import_id'] === null));
        $ids        = [];
        $duplicates = [];
        foreach (array_chunk($payload, max(1, $this->config->bulkChunkSize)) as $chunk) {
            $data       = $this->ynab->createTransactions($run['plan_id'], $chunk);
            $ids        = array_merge($ids, $data['transaction_ids'] ?? []);
            $duplicates = array_merge($duplicates, $data['duplicate_import_ids'] ?? []);
        }

        $commit = [
            'created'              => count($ids),
            'transaction_ids'      => $ids,
            'duplicate_import_ids' => $duplicates,
            'unlinked'             => $unlinked,
            'skipped'              => $skipped,
            'moved'                => count($movedIds),
            'moved_ids'            => $movedIds,
            'move_failed_ids'      => $moveFailed,
            'cleared'              => count($clearedIds),
            'cleared_ids'          => $clearedIds,
            'clear_failed_ids'     => $clearFailed,
            'committed_at'         => date('Y-m-d H:i:s'),
        ];

        // history of confirmations: a run can be refreshed and confirmed again
        $result            = $run['result_json'];
        $result['commits'] = [...self::commitsOf($result), $commit];
        unset($result['commit']);

        $this->runs->update($runId, [
            'status'        => ImportRunModel::STATUS_COMMITTED,
            'created_count' => (int) ($run['created_count'] ?? 0) + count($ids),
            'result_json'   => $result,
        ]);

        return $commit;
    }

    /** YNAB cleared status set on statement-confirmed transactions. */
    public const CLEARED = 'cleared';

    /**
     * Fields to change on a YNAB transaction (summary) confirmed by the statement:
     * cleared if still uncleared (a reconciled one keeps its status), approved if not yet.
     */
    public static function statusChanges(array $tx): array
    {
        $changes = [];
        if (($tx['cleared'] ?? null) === 'uncleared') {
            $changes['cleared'] = self::CLEARED;
        }
        if (($tx['approved'] ?? null) === false) {
            $changes['approved'] = true;
        }

        return $changes;
    }

    /**
     * Bulk partial update; a transaction counts as updated only if YNAB returns it
     * with every requested value.
     *
     * @param list<array> $updates each with `id` and the fields to change
     *
     * @return array{0: list<string>, 1: list<string>} [updated ids, failed ids]
     */
    private function patch(string $planId, array $updates): array
    {
        $ok     = [];
        $failed = [];
        foreach (array_chunk($updates, max(1, $this->config->bulkChunkSize)) as $chunk) {
            $data  = $this->ynab->updateTransactions($planId, $chunk);
            $saved = array_column($data['transactions'] ?? [], null, 'id');
            foreach ($chunk as $u) {
                $back = $saved[$u['id']] ?? [];
                if (array_intersect_key($back, $u) == $u) {
                    $ok[] = $u['id'];
                } else {
                    $failed[] = $u['id'];
                }
            }
        }

        return [$ok, $failed];
    }

    /** Days around an imported transaction where YNAB looks for one entered by hand to merge it into. */
    public const YNAB_MATCH_DAYS = 10;

    /**
     * YNAB merges a transaction created with an import_id into one entered by hand (no import_id) of the
     * same account and amount, dated within ±YNAB_MATCH_DAYS days, even if approved and cleared: the
     * statement row then lands on whatever transaction YNAB picks, possibly one already paired with another
     * row (two -7,00 a few days apart get swapped), and its import_id pins that pairing forever.
     * Such rows are created without import_id: later analyses pair them by amount and date.
     *
     * @param list<array> $payload transactions to create (toYnabTransaction())
     *
     * @return list<array>
     */
    private function unlinkMergeable(string $planId, string $accountId, array $payload): array
    {
        if ($payload === []) {
            return [];
        }

        $dates = array_column($payload, 'date');
        $byHand = [];
        foreach ($this->ynab->getTransactions($planId, $accountId, $this->shiftDate(min($dates), -self::YNAB_MATCH_DAYS), $this->shiftDate(max($dates), self::YNAB_MATCH_DAYS)) as $tx) {
            if (empty($tx['deleted']) && empty($tx['import_id']) && empty($tx['matched_transaction_id'])) {
                $byHand[(int) $tx['amount']][] = $tx['date'];
            }
        }

        foreach ($payload as &$tx) {
            foreach ($byHand[$tx['amount']] ?? [] as $date) {
                if ((new DateTimeImmutable($date))->diff(new DateTimeImmutable($tx['date']))->days <= self::YNAB_MATCH_DAYS) {
                    $tx['import_id'] = null;

                    break;
                }
            }
        }
        unset($tx);

        return $payload;
    }

    /**
     * Amount typed by hand ("62,94", "62.94", "62") → milliunits; null if not a positive amount.
     * Comma or dot is the decimal separator, at most two decimals: no thousands separator, so "1.234" is refused.
     */
    public static function typedAmount(string $value): ?int
    {
        $value = str_replace([' ', "\u{A0}"], '', trim($value));
        if (! preg_match('/^\d+(?:[.,]\d{1,2})?$/', $value)) {
            return null;
        }
        $milli = EnableBankingMapper::toMilli(str_replace(',', '.', $value));

        return $milli !== null && $milli > 0 ? $milli : null;
    }

    /** @param ?int $amountMilli amount in the account's currency, given by hand for a row in another currency */
    public function toYnabTransaction(array $row, string $accountId, bool $flagRed = false, ?int $amountMilli = null): array
    {
        $payee = $row['payee'] !== '' ? mb_substr($row['payee'], 0, 200) : null;
        $memo  = $row['memo'] !== '' ? mb_substr($row['memo'], 0, 500) : null;

        return ($flagRed ? ['flag_color' => TransactionMatcher::HOLDING_FLAG] : []) + [
            'account_id' => $accountId,
            'date'       => $row['date'],
            'amount'     => $amountMilli ?? (int) $row['amount_milli'],
            'payee_name' => $payee,
            'memo'       => $memo,
            'cleared'    => $this->config->defaultCleared,
            'approved'   => $this->config->defaultApproved,
            'import_id'  => $row['import_id'],
        ];
    }

    private function shiftDate(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
