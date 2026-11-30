<?php

namespace App\Libraries\Import;

use App\Libraries\Ynab\YnabClient;
use App\Models\ImportRunModel;
use Config\Ynab as YnabConfig;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

/**
 * Orchestrates: parse statement → fetch YNAB transactions → match → persist run → commit.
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
    ): array {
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

        $parsed = $this->parser->parse($filePath, pathinfo($originalName, PATHINFO_EXTENSION), $profile);
        if ($parsed->rows === []) {
            throw new InvalidArgumentException(
                'Nessun movimento valido trovato nel file. ' . implode(' ', array_slice($parsed->warnings, 0, 5)),
            );
        }

        StatementRow::assignImportIds($parsed->rows, $accountId);

        // fetch window covers every date of the file (main and check date) ± tolerance;
        // the run's period is the one used for the "solo su YNAB" check
        $from  = $parsed->periodFrom();
        $to    = $parsed->periodTo();
        $since = $this->shiftDate(min($parsed->allDates()), -$toleranceDays);
        $until = $this->shiftDate(max($parsed->allDates()), $toleranceDays);

        $transactions = $this->ynab->getTransactions($planId, $accountId, $since, $until);
        $holdingTxs   = $holding !== null ? $this->ynab->getTransactions($planId, $holding['id'], $since, $until) : [];
        $result       = $this->matcher->match($parsed->rows, $transactions, $toleranceDays, null, $holdingTxs);

        $result['warnings'] = $parsed->warnings;
        $result['summary']  = [
            'rows'      => count($parsed->rows),
            'matched'   => count($result['matched']),
            'to_move'   => count($result['to_move']),
            'missing'   => count($result['missing']),
            'ynab_only' => count($result['ynab_only']),
        ];

        $data = [
            'profile_id'     => $profile['id'] ?? null,
            'plan_id'        => $planId,
            'account_id'     => $accountId,
            'account_name'   => $account['name'],
            'holding_account_id'   => $holding['id'] ?? null,
            'holding_account_name' => $holding['name'] ?? null,
            'filename'       => mb_substr($originalName, 0, 255),
            'date_from'      => $from,
            'date_to'        => $to,
            'tolerance_days' => $toleranceDays,
            'rows_json'      => array_map(static fn (StatementRow $r) => $r->toArray(), $parsed->rows),
            'result_json'    => $result,
            'status'         => ImportRunModel::STATUS_ANALYZED,
            'created_count'  => 0,
        ];

        $id = $this->runs->insert($data, true);

        return ['id' => (int) $id] + $data;
    }

    /**
     * Applies the user's choices of a run on YNAB:
     *  - moves the selected holding-account transactions to the target account (only account_id changes);
     *  - creates the selected missing rows.
     * Both steps are idempotent, so a retry after a partial failure is safe.
     *
     * @param list<int> $rowIndexes  missing rows to create (StatementRow::$index)
     * @param list<int> $moveIndexes rows whose matched holding-account transaction must be moved
     */
    public function commit(int $runId, array $rowIndexes, array $moveIndexes = []): array
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            throw new InvalidArgumentException('Import non trovato');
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
            $payload[] = $this->toYnabTransaction($row, $run['account_id']);
        }

        $wantedMoves = array_flip(array_map('intval', $moveIndexes));
        $moves       = [];
        foreach ($run['result_json']['to_move'] ?? [] as $move) {
            if (isset($wantedMoves[$move['row']['index']])) {
                $moves[] = ['id' => $move['ynab']['id'], 'account_id' => $run['account_id']];
            }
        }

        if ($payload === [] && $moves === []) {
            throw new InvalidArgumentException('Nessun movimento selezionato da inserire o spostare');
        }

        // 1. moves: PATCH only id + account_id, then check YNAB really moved them
        $movedIds   = [];
        $moveFailed = [];
        foreach (array_chunk($moves, max(1, $this->config->bulkChunkSize)) as $chunk) {
            $data    = $this->ynab->updateTransactions($run['plan_id'], $chunk);
            $saved   = [];
            foreach ($data['transactions'] ?? [] as $tx) {
                $saved[$tx['id']] = $tx['account_id'] ?? null;
            }
            foreach ($chunk as $m) {
                if (($saved[$m['id']] ?? null) === $run['account_id']) {
                    $movedIds[] = $m['id'];
                } else {
                    $moveFailed[] = $m['id'];
                }
            }
        }

        // 2. creations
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
            'skipped'              => $skipped,
            'moved'                => count($movedIds),
            'moved_ids'            => $movedIds,
            'move_failed_ids'      => $moveFailed,
            'committed_at'         => date('Y-m-d H:i:s'),
        ];

        $result           = $run['result_json'];
        $result['commit'] = $commit;

        $this->runs->update($runId, [
            'status'        => ImportRunModel::STATUS_COMMITTED,
            'created_count' => count($ids),
            'result_json'   => $result,
        ]);

        return $commit;
    }

    public function toYnabTransaction(array $row, string $accountId): array
    {
        $payee = $row['payee'] !== '' ? mb_substr($row['payee'], 0, 200) : null;
        $memo  = $row['memo'] !== '' ? mb_substr($row['memo'], 0, 500) : null;

        return [
            'account_id' => $accountId,
            'date'       => $row['date'],
            'amount'     => (int) $row['amount_milli'],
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
