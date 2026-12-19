<?php
/** @var array $run */
$result    = $run['result_json'];
$summary   = $result['summary'];
$committed = $run['status'] === 'committed';
$commits   = $result['commits'] ?? [];
$accounts  = [$run['account_id'] => $run['account_name'], $run['holding_account_id'] => $run['holding_account_name']];
$insertableCount = count(array_filter($result['missing'], static fn ($m) => $m['insertable']));
$kinds = [
    'src'      => 'pagata da me, quota uguale',
    'split'    => 'pagato più della mia quota',
    'transfer' => 'pagata per gli altri',
    'two'      => 'pagato meno della mia quota',
    'sw'       => 'pagata da altri',
    'payment'  => 'rimborso',
];
$account = static fn (?string $id): string => esc($accounts[$id] ?? (string) $id);
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<hgroup>
    <h2>Import #<?= $run['id'] ?> – <?= esc($run['filename']) ?></h2>
    <p>
        Spese create o modificate dal <?= date_it($result['settings']['since'] ?? $run['date_from']) ?>
        <?php if ($summary['expenses'] > 0): ?>(date <?= date_it($run['date_from']) ?> – <?= date_it($run['date_to']) ?>)<?php endif ?>,
        conto sorgente <strong><?= esc($run['account_name']) ?></strong>,
        conto Splitwise <strong><?= esc($run['holding_account_name']) ?></strong>
        <?php if ($committed): ?><span class="badge">confermato</span><?php endif ?>
    </p>
</hgroup>

<form method="post" action="<?= site_url('splitwise/' . $run['id'] . '/refresh') ?>" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <?= csrf_field() ?>
    <button type="submit" class="secondary" style="margin:0">Ricontrolla</button>
    <span class="muted">
        Rilegge Splitwise e YNAB<?php if (! empty($result['refreshed_at'])): ?>
        · ultimo controllo: <?= esc(date('d/m/Y H:i', strtotime($result['refreshed_at']))) ?><?php endif ?>
    </span>
</form>

<div class="summary">
    <article><strong><?= $summary['expenses'] ?></strong><?= $summary['expenses'] === 1 ? 'spesa' : 'spese' ?> Splitwise</article>
    <article><strong><?= $summary['present'] ?></strong>già su YNAB</article>
    <article><strong><?= $summary['missing'] ?></strong><?= $committed ? ($summary['missing'] === 1 ? 'creata' : 'create') : 'da creare' ?></article>
    <article><strong><?= count($result['warnings']) ?></strong><?= count($result['warnings']) === 1 ? 'ignorata' : 'ignorate' ?></article>
</div>

<?php foreach ($commits as $commit): ?>
    <article>
        <strong>Conferma del <?= esc($commit['committed_at']) ?>:</strong>
        <?= plural($commit['created'], 'movimento creato', 'movimenti creati') ?> su YNAB<?php if ($commit['duplicate_import_ids']): ?>, <?= plural(count($commit['duplicate_import_ids']), 'già presente', 'già presenti') ?> (import_id duplicato)<?php endif ?><?php if (! empty($commit['counterparts_cleared'])): ?>, <?= plural($commit['counterparts_cleared'], 'trasferimento marcato cleared e approvato', 'trasferimenti marcati cleared e approvati') ?> sul conto <?= esc($run['holding_account_name'] ?? 'Splitwise') ?><?php endif ?>.
        <?php if (! empty($commit['counterparts_error'])): ?>
            <p class="flash-error">Trasferimenti non marcati cleared e approvati sul conto <?= esc($run['holding_account_name'] ?? 'Splitwise') ?>: <?= esc($commit['counterparts_error']) ?>. Le transazioni sono state create: marcarli a mano.</p>
        <?php endif ?>
    </article>
<?php endforeach ?>

<?php if ($result['warnings']): ?>
    <details>
        <summary><?= count($result['warnings']) ?> spese ignorate</summary>
        <ul class="muted"><?php foreach ($result['warnings'] as $w): ?><li><?= esc($w) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>

<form method="post" action="<?= site_url('splitwise/' . $run['id'] . '/commit') ?>" data-confirm="Creare su YNAB i movimenti delle spese selezionate?">
    <?= csrf_field() ?>
<section class="group">
    <h3>➕ <?= $committed ? 'Create su YNAB' : 'Da creare su YNAB' ?> (<?= $summary['missing'] ?>)</h3>
    <p class="muted">Tutti i movimenti vengono creati con flag rosso; le quote restano senza categoria.</p>
    <?php if ($result['missing'] === []): ?>
        <p>Nessuna: tutte le spese sono già su YNAB.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed && $insertableCount): ?><input type="checkbox" class="check-all" data-target="exp-cb" checked aria-label="Seleziona tutte"><?php endif ?></th>
            <th>Data</th><th>Spesa</th><th>Movimenti YNAB</th><th class="num">Costo</th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['missing'] as $e): ?>
            <tr>
                <td>
                    <?php if (! $committed && $e['insertable']): ?>
                        <input type="checkbox" name="expenses[]" value="<?= $e['expense_id'] ?>" checked class="exp-cb" aria-labelledby="exp-<?= $e['expense_id'] ?>-date exp-<?= $e['expense_id'] ?>-desc">
                    <?php elseif (! $e['insertable']): ?>
                        <span title="<?= esc($e['reason'] ?? '', 'attr') ?>">⛔</span>
                    <?php endif ?>
                </td>
                <td class="date" id="exp-<?= $e['expense_id'] ?>-date"><?= date_it($e['date']) ?></td>
                <td>
                    <span id="exp-<?= $e['expense_id'] ?>-desc"><?= esc($e['description']) ?></span> <span class="badge"><?= esc($kinds[$e['kind']] ?? $e['kind']) ?></span>
                    <br><span class="muted"><?= esc($e['group']) ?> · <?= esc($e['memo']) ?></span>
                    <?php if ($e['reason']): ?><br><em><?= esc($e['reason']) ?></em><?php endif ?>
                </td>
                <td>
                    <?php foreach ($e['transactions'] as $tx): ?>
                        <div>
                            <?= $account($tx['account_id']) ?>: <span class="<?= $tx['amount'] < 0 ? 'neg' : 'pos' ?>"><?= milli($tx['amount']) ?></span>
                            <?php if (! empty($tx['payee_id'])): ?><span class="muted">↔ trasferimento con <?= esc($run['holding_account_name']) ?></span><?php endif ?>
                            <?php foreach ($tx['subtransactions'] ?? [] as $sub): ?>
                                <br><span class="muted">↳ <?= milli($sub['amount']) ?> <?= ! empty($sub['payee_id']) ? 'trasferimento a ' . esc($run['holding_account_name']) : 'senza categoria' ?></span>
                            <?php endforeach ?>
                        </div>
                    <?php endforeach ?>
                </td>
                <?= view('partials/amount', ['amount' => -$e['cost']], ['saveData' => false]) ?>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</section>

    <?php if (! $committed && $insertableCount > 0): ?>
        <button type="submit">Crea su YNAB le selezionate</button>
    <?php endif ?>
</form>

<details class="group">
    <summary><h3 style="display:inline">✅ Già su YNAB (<?= $summary['present'] ?>)</h3></summary>
    <p class="muted">Spese con una transazione del plan YNAB, su qualunque conto, che ha il loro id Splitwise nell'import_id o nel memo.</p>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Data</th><th>Spesa</th><th>Transazioni YNAB</th><th class="num">Costo</th></tr></thead>
        <tbody>
        <?php foreach ($result['present'] as $e): ?>
            <tr>
                <td class="date"><?= date_it($e['date']) ?></td>
                <td><?= esc($e['description']) ?><br><span class="muted"><?= esc($e['group']) ?></span></td>
                <td>
                    <?php foreach ($e['ynab'] as $t): ?>
                        <div><?= date_it($t['date']) ?> · <?= isset($t['account_name']) ? esc($t['account_name']) : $account($t['account_id']) ?>: <span class="<?= $t['amount'] < 0 ? 'neg' : 'pos' ?>"><?= milli($t['amount']) ?></span></div>
                    <?php endforeach ?>
                </td>
                <?= view('partials/amount', ['amount' => -$e['cost']], ['saveData' => false]) ?>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
</details>

<p><a href="<?= site_url('splitwise') ?>">← Nuovo import Splitwise</a></p>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
document.querySelectorAll('.check-all').forEach(all => all.addEventListener('change', () =>
    document.querySelectorAll('.' + all.dataset.target).forEach(cb => cb.checked = all.checked)));
</script>
<?= $this->endSection() ?>
