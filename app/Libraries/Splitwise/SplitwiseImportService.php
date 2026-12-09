<?php

namespace App\Libraries\Splitwise;

use App\Libraries\Import\ReconcileService;
use App\Libraries\Ynab\YnabClient;
use App\Libraries\Ynab\YnabException;
use App\Models\ImportRunModel;
use App\Models\SplitwiseSettingsModel;
use Config\Splitwise as SplitwiseConfig;
use Config\Ynab as YnabConfig;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

/**
 * Splitwise → YNAB: reads the expenses of the chosen groups, maps them (SplitwiseMapper),
 * marks the ones already on YNAB, stores the run and creates the selected ones.
 *
 * An expense is already on YNAB when a transaction of any account of the plan has
 * import_id "SW:{id}" ("SW:{id}:sw") or "Splitwise ({id})" in its memo or in a split's memo.
 * No amount/date matching.
 */
class SplitwiseImportService
{
    public function __construct(
        private readonly SplitwiseClient $splitwise,
        private readonly YnabClient $ynab,
        private readonly SplitwiseMapper $mapper,
        private readonly ImportRunModel $runs,
        private readonly SplitwiseSettingsModel $settings,
        private readonly YnabConfig $ynabConfig,
        private readonly SplitwiseConfig $config,
    ) {
    }

    /**
     * @param string $since Y-m-d, expenses created or changed on or after this day (any expense date)
     *
     * @return array the stored run
     */
    public function analyze(string $since): array
    {
        $since    = $this->checkDate($since);
        $settings = $this->settings->current();
        if (! SplitwiseSettingsModel::isComplete($settings)) {
            throw new InvalidArgumentException('Impostazioni Splitwise incomplete: scegliere plan, conti e gruppi');
        }

        $snapshot = [
            'since'          => $since,
            'plan_id'        => $settings['plan_id'],
            'src_account_id' => $settings['src_account_id'],
            'sw_account_id'  => $settings['sw_account_id'],
            'group_ids'      => $settings['group_ids'],
        ];
        [$result, $accounts] = $this->compute($snapshot);
        $result['commits']   = [];

        $data = $this->runData($snapshot, $result, $accounts);
        $id   = $this->runs->insert($data, true);

        return ['id' => (int) $id] + $data;
    }

    /**
     * Reads Splitwise and YNAB again with the run's settings and date.
     */
    public function refresh(int $runId): array
    {
        $run = $this->findRun($runId);

        [$result, $accounts]    = $this->compute($run['result_json']['settings']);
        $result['commits']      = $run['result_json']['commits'] ?? [];
        $result['refreshed_at'] = date('Y-m-d H:i:s');

        // the confirmations history (and so created_count) is kept
        $data = $this->runData($run['result_json']['settings'], $result, $accounts);
        unset($data['created_count'], $data['source'], $data['profile_id']);
        $this->runs->update($runId, $data);

        return $data + $run;
    }

    /**
     * Creates on YNAB the transactions of the selected expenses still missing.
     *
     * @param list<int> $expenseIds
     */
    public function commit(int $runId, array $expenseIds): array
    {
        $run = $this->findRun($runId);
        if ($run['status'] !== ImportRunModel::STATUS_ANALYZED) {
            throw new DomainException('Questo import è già stato confermato: ricontrollare su Splitwise e YNAB');
        }

        $wanted  = array_flip(array_map('intval', $expenseIds));
        $payload = [];
        $skipped = [];
        foreach ($run['result_json']['missing'] ?? [] as $entry) {
            if (! isset($wanted[$entry['expense_id']])) {
                continue;
            }
            if (empty($entry['insertable'])) {
                $skipped[] = $entry['expense_id'];

                continue;
            }
            foreach ($entry['transactions'] as $tx) {
                $payload[] = $tx + [
                    'cleared'  => self::onSource($tx, $run) ? 'uncleared' : $this->ynabConfig->defaultCleared,
                    // approved only on the Splitwise account, never on the source account
                    'approved' => ! self::onSource($tx, $run),
                ];
            }
        }
        if ($payload === []) {
            throw new InvalidArgumentException('Nessuna spesa selezionata da inserire');
        }

        $ids          = [];
        $duplicates   = [];
        $counterparts = [];
        foreach (array_chunk($payload, max(1, $this->ynabConfig->bulkChunkSize)) as $chunk) {
            $data         = $this->ynab->createTransactions($run['plan_id'], $chunk);
            $ids          = array_merge($ids, $data['transaction_ids'] ?? []);
            $duplicates   = array_merge($duplicates, $data['duplicate_import_ids'] ?? []);
            $counterparts = array_merge($counterparts, self::transferCounterparts($data['transactions'] ?? [], (string) ($run['holding_account_id'] ?? '')));
        }

        $commit = [
            'created'              => count($ids),
            'transaction_ids'      => $ids,
            'duplicate_import_ids' => $duplicates,
            'skipped'              => $skipped,
            'committed_at'         => date('Y-m-d H:i:s'),
        ] + $this->clearCounterparts($run['plan_id'], $counterparts);

        $result            = $run['result_json'];
        $result['commits'] = [...ReconcileService::commitsOf($result), $commit];

        $this->runs->update($runId, [
            'status'        => ImportRunModel::STATUS_COMMITTED,
            'created_count' => (int) ($run['created_count'] ?? 0) + count($ids),
            'result_json'   => $result,
        ]);

        return $commit;
    }

    /**
     * Whether a transaction is on the source account (a card, a bank account): there it is confirmed
     * later by the import of its statement, so it starts uncleared and not approved, splits
     * included. On the Splitwise account Splitwise itself is the statement: cleared and approved.
     */
    private static function onSource(array $tx, array $run): bool
    {
        $source = (string) ($run['account_id'] ?? '');

        return $source !== '' && ($tx['account_id'] ?? null) === $source;
    }

    /**
     * Ids of the transactions YNAB created on the Splitwise account as the other side of a transfer
     * (a whole transaction or a subtransaction of a split).
     *
     * @param list<array<string, mixed>> $transactions created transactions, as returned by the API
     *
     * @return list<string>
     */
    public static function transferCounterparts(array $transactions, string $swAccountId): array
    {
        if ($swAccountId === '') {
            return [];
        }
        $ids = [];
        foreach ($transactions as $tx) {
            foreach ([$tx, ...($tx['subtransactions'] ?? [])] as $t) {
                if (($t['transfer_account_id'] ?? null) === $swAccountId && ! empty($t['transfer_transaction_id'])) {
                    $ids[] = (string) $t['transfer_transaction_id'];
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Transfer counterparts on the Splitwise account: cleared (default) and approved, like the other
     * transactions created there (YNAB creates them uncleared and not approved). A failure does not
     * undo the import: it is reported.
     *
     * @param list<string> $ids
     *
     * @return array{counterparts_cleared?: int, counterparts_error?: string}
     */
    private function clearCounterparts(string $planId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $changes = ['cleared' => $this->ynabConfig->defaultCleared, 'approved' => true];

        try {
            $updated = 0;
            foreach (array_chunk($ids, max(1, $this->ynabConfig->bulkChunkSize)) as $chunk) {
                $data = $this->ynab->updateTransactions($planId, array_map(static fn (string $id) => ['id' => $id] + $changes, $chunk));
                $updated += count($data['transaction_ids'] ?? []);
            }

            return ['counterparts_cleared' => $updated];
        } catch (YnabException $e) {
            return ['counterparts_error' => $e->getMessage()];
        }
    }

    /**
     * @return array{0: array, 1: array{src: array, sw: array}} [result, YNAB accounts]
     */
    private function compute(array $settings): array
    {
        $planId = $settings['plan_id'];
        $src    = $this->ynab->findAccount($planId, $settings['src_account_id']);
        $sw     = $this->ynab->findAccount($planId, $settings['sw_account_id']);
        if ($src === null || $sw === null) {
            throw new InvalidArgumentException('Conto YNAB delle impostazioni Splitwise non trovato nel plan');
        }
        if (empty($sw['transfer_payee_id'])) {
            throw new InvalidArgumentException('YNAB non indica il beneficiario per i trasferimenti verso ' . $sw['name']);
        }
        $ids = ['src' => $src['id'], 'sw' => $sw['id'], 'sw_payee' => $sw['transfer_payee_id']];

        $me     = $this->splitwise->getCurrentUser();
        $groups = array_column($this->splitwise->getGroups(), null, 'id');

        $tz         = new DateTimeZone($this->config->timezone);
        $updatedAfter = (new DateTimeImmutable($settings['since'] . ' 00:00:00', $tz))->format(DATE_ATOM);

        $entries  = [];
        $warnings = [];
        foreach ($settings['group_ids'] as $groupId) {
            $group = $groups[$groupId] ?? null;
            if ($group === null) {
                $warnings[] = "Gruppo Splitwise {$groupId} non trovato: è stato ignorato";

                continue;
            }
            foreach ($this->splitwise->getExpenses($groupId, $updatedAfter) as $expense) {
                $entry = $this->mapper->map($expense, $me['id'], $group['members'], $ids);
                if (is_string($entry)) {
                    $warnings[] = $entry;
                } elseif ($entry !== null) {
                    $entries[] = ['group' => $group['name']] + $entry;
                }
            }
        }

        // expenses can be dated before $since: read YNAB from the oldest one.
        // Every account of the plan: an expense may have been recorded elsewhere (e.g. cash).
        $from   = $entries === [] ? $settings['since'] : min(array_column($entries, 'date'));
        $result = self::classify($entries, $this->ynab->getPlanTransactions($planId, $from), date('Y-m-d'));

        $result['warnings'] = $warnings;
        $result['settings'] = $settings;
        $result['me']       = $me['first_name'];
        $result['groups']   = array_values(array_filter(array_map(
            static fn (int $id): ?string => $groups[$id]['name'] ?? null,
            $settings['group_ids'],
        )));

        return [$result, ['src' => $src, 'sw' => $sw]];
    }

    /**
     * Splits the entries into already on YNAB (present) and to create (missing), newest first.
     */
    public static function classify(array $entries, array $transactions, string $today): array
    {
        $found = [];
        foreach ($transactions as $tx) {
            if (! empty($tx['deleted'])) {
                continue;
            }
            $id = self::expenseIdOf($tx);
            if ($id !== null) {
                $found[$id][] = [
                    'id'         => $tx['id'],
                    'account_id' => $tx['account_id'] ?? null,
                    'account_name' => $tx['account_name'] ?? null,
                    'date'       => $tx['date'],
                    'amount'     => (int) $tx['amount'],
                    'payee_name' => $tx['payee_name'] ?? null,
                    'memo'       => $tx['memo'] ?? null,
                ];
            }
        }

        usort($entries, static fn (array $a, array $b): int => [$b['date'], $b['expense_id']] <=> [$a['date'], $a['expense_id']]);

        $result = ['missing' => [], 'present' => []];
        foreach ($entries as $entry) {
            if (isset($found[$entry['expense_id']])) {
                $result['present'][] = $entry + ['ynab' => $found[$entry['expense_id']]];

                continue;
            }
            $future              = $entry['date'] > $today;
            $result['missing'][] = $entry + [
                'insertable' => ! $future,
                'reason'     => $future ? 'Data futura: YNAB non accetta transazioni con data futura' : null,
            ];
        }
        $result['summary'] = [
            'expenses' => count($entries),
            'missing'  => count($result['missing']),
            'present'  => count($result['present']),
        ];

        return $result;
    }

    /** Splitwise expense id of a YNAB transaction created by this import (import_id or memo). */
    public static function expenseIdOf(array $tx): ?int
    {
        if (preg_match('/^SW:(\d+)(?::sw)?$/', (string) ($tx['import_id'] ?? ''), $m)
            || preg_match('/Splitwise \((\d+)\)/', (string) ($tx['memo'] ?? ''), $m)) {
            return (int) $m[1];
        }
        foreach ($tx['subtransactions'] ?? [] as $sub) {
            if (preg_match('/Splitwise \((\d+)\)/', (string) ($sub['memo'] ?? ''), $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    private function runData(array $settings, array $result, array $accounts): array
    {
        $dates = array_column([...$result['missing'], ...$result['present']], 'date');

        return [
            'source'               => ImportRunModel::SOURCE_SPLITWISE,
            'profile_id'           => null,
            'plan_id'              => $settings['plan_id'],
            'account_id'           => $accounts['src']['id'],
            'account_name'         => $accounts['src']['name'],
            'holding_account_id'   => $accounts['sw']['id'],
            'holding_account_name' => $accounts['sw']['name'],
            'filename'             => mb_substr('Splitwise: ' . implode(', ', $result['groups']), 0, 255),
            // period of the expenses found; the chosen day stays in result_json.settings.since
            'date_from'            => $dates === [] ? $settings['since'] : min($dates),
            'date_to'              => $dates === [] ? $settings['since'] : max($dates),
            'tolerance_days'       => 0,
            'rows_json'            => [],
            'result_json'          => $result,
            'status'               => ImportRunModel::STATUS_ANALYZED,
            'created_count'        => 0,
        ];
    }

    private function findRun(int $runId): array
    {
        $run = $this->runs->find($runId);
        if ($run === null || ($run['source'] ?? null) !== ImportRunModel::SOURCE_SPLITWISE) {
            throw new InvalidArgumentException('Import Splitwise non trovato');
        }

        return $run;
    }

    private function checkDate(string $date): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Data di inizio non valida');
        }
        if ($date > date('Y-m-d')) {
            throw new InvalidArgumentException('La data di inizio non può essere futura');
        }

        return $date;
    }
}
