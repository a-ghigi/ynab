<?php
/** @var array $run */
$result    = $run['result_json'];
$summary   = $result['summary'];
$committed = $run['status'] === 'committed';
$commits   = \App\Libraries\Import\ReconcileService::commitsOf($result);
// also for runs analyzed with an older ordering
$result    = \App\Libraries\Import\TransactionMatcher::sortResult($result);
$insertableCount = count(array_filter($result['missing'], static fn ($m) => $m['insertable']));
$toMove    = $result['to_move'] ?? [];   // runs analyzed before the holding-account feature have no key
$holding   = $run['holding_account_name'] ?? null;
$canCommit = ! $committed && ($insertableCount > 0 || $toMove !== []);
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<hgroup>
    <h2>Import #<?= $run['id'] ?> – <?= esc($run['filename']) ?></h2>
    <p>
        Account <strong><?= esc($run['account_name']) ?></strong>,
        <?php if ($holding): ?>account di appoggio <strong><?= esc($holding) ?></strong>,<?php endif ?>
        periodo <?= date_it($run['date_from']) ?> – <?= date_it($run['date_to']) ?>,
        tolleranza ±<?= $run['tolerance_days'] ?> gg
        <?php if ($committed): ?><span class="badge">confermato</span><?php endif ?>
    </p>
</hgroup>

<form method="post" action="<?= site_url('import/' . $run['id'] . '/refresh') ?>" style="display:flex;gap:1rem;align-items:center;flex-wrap:wrap">
    <?= csrf_field() ?>
    <button type="submit" class="secondary" style="margin:0">Ricontrolla su YNAB</button>
    <span class="muted">
        Rilegge YNAB e aggiorna il report senza ricaricare il file<?php if (! empty($result['refreshed_at'])): ?>
        · ultimo controllo: <?= esc(date('d/m/Y H:i', strtotime($result['refreshed_at']))) ?><?php endif ?>
    </span>
</form>

<div class="summary">
    <article><strong><?= $summary['rows'] ?></strong>movimenti nel file</article>
    <article><strong><?= $summary['matched'] ?></strong>già su YNAB</article>
    <?php if ($holding): ?><article><strong><?= count($toMove) ?></strong>da spostare da <?= esc($holding) ?></article><?php endif ?>
    <article><strong><?= $summary['missing'] ?></strong>mancanti su YNAB</article>
    <article><strong><?= $summary['ynab_only'] ?></strong>solo su YNAB</article>
</div>

<?php foreach ($commits as $commit): ?>
    <article>
        <strong>Conferma del <?= esc($commit['committed_at']) ?>:</strong>
        <?= $commit['created'] ?> movimenti creati su YNAB<?php if ($commit['duplicate_import_ids']): ?>, <?= count($commit['duplicate_import_ids']) ?> già presenti (import_id duplicato)<?php endif ?><?php if (! empty($commit['moved'])): ?>, <?= $commit['moved'] ?> spostati da <?= esc($holding ?? 'account di appoggio') ?><?php endif ?>.
        <?php if (! empty($commit['move_failed_ids'])): ?>
            <p class="flash-error"><?= count($commit['move_failed_ids']) ?> movimenti non risultano spostati da YNAB: controllali a mano nell'account <?= esc($holding ?? '') ?>.</p>
        <?php endif ?>
    </article>
<?php endforeach ?>

<?php if ($result['warnings']): ?>
    <details>
        <summary><?= count($result['warnings']) ?> righe del file ignorate</summary>
        <ul class="muted"><?php foreach ($result['warnings'] as $w): ?><li><?= esc($w) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>

<form method="post" action="<?= site_url('import/' . $run['id'] . '/commit') ?>">
    <?= csrf_field() ?>

<?php if ($holding): ?>
<section class="group">
    <h3>↪️ Da spostare da <?= esc($holding) ?> (<?= count($toMove) ?>)</h3>
    <p class="muted">Movimenti del file trovati in <?= esc($holding) ?> con flag rosso: invece di crearne di nuovi, la transazione esistente viene spostata su <?= esc($run['account_name']) ?> (cambia solo l'account; flag, categoria e note restano invariati).</p>
    <?php if ($toMove === []): ?>
        <p>Nessuno.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed): ?><input type="checkbox" class="check-all" data-target="move-cb" checked aria-label="Seleziona tutti"><?php endif ?></th>
            <th>Data file</th><th>Data <?= esc($holding) ?></th><th>Descrizione file</th><th>Beneficiario <?= esc($holding) ?></th><th>Note <?= esc($holding) ?></th><th class="num">Importo</th>
        </tr></thead>
        <tbody>
        <?php foreach ($toMove as $mv): $r = $mv['row']; $t = $mv['ynab']; ?>
            <tr>
                <td><?php if (! $committed): ?><input type="checkbox" name="move[]" value="<?= $r['index'] ?>" checked class="move-cb"><?php endif ?></td>
                <td class="date"><?= row_dates($r) ?></td>
                <td class="date"><?= date_it($t['date']) ?><?php if ($mv['date_diff']): ?> <span class="muted">(<?= $mv['date_diff'] ?> gg)</span><?php endif ?></td>
                <td><?= esc(trim($r['payee'] . ' ' . $r['memo'])) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?></td>
                <td class="muted"><?= esc($t['memo'] ?? '') ?></td>
                <?= view('partials/amount', ['amount' => $r['amount_milli']]) ?>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</section>
<?php endif ?>

<section class="group">
    <h3>➕ Mancanti su YNAB (<?= $summary['missing'] ?>)</h3>
    <?php if ($result['missing'] === []): ?>
        <p>Nessuno: tutti i movimenti del file sono già su YNAB<?= $toMove !== [] ? ' o da spostare' : '' ?>.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed && $insertableCount): ?><input type="checkbox" class="check-all" data-target="row-cb" checked aria-label="Seleziona tutti"><?php endif ?></th>
            <th>Data</th><th>Beneficiario</th><th>Note</th><th class="num">Importo</th><th>Riga</th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['missing'] as $m): $r = $m['row']; ?>
            <tr>
                <td>
                    <?php if (! $committed && $m['insertable']): ?>
                        <input type="checkbox" name="rows[]" value="<?= $r['index'] ?>" checked class="row-cb">
                    <?php elseif (! $m['insertable']): ?>
                        <span title="<?= esc($m['reason'] ?? '', 'attr') ?>">⛔</span>
                    <?php endif ?>
                </td>
                <td class="date"><?= row_dates($r) ?></td>
                <td><?= esc($r['payee']) ?></td>
                <td class="muted"><?= esc($r['memo']) ?><?php if ($m['reason']): ?><br><em><?= esc($m['reason']) ?></em><?php endif ?></td>
                <?= view('partials/amount', ['amount' => $r['amount_milli']]) ?>
                <td class="muted"><?= $r['line'] ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</section>

    <?php if ($canCommit): ?>
        <button type="submit" onclick="return confirm('Applicare su YNAB inserimenti e spostamenti selezionati?')">Conferma su YNAB i selezionati</button>
    <?php endif ?>
</form>

<section class="group">
<h3>⚠️ Solo su YNAB (<?= $summary['ynab_only'] ?>)</h3>
<p class="muted">Transazioni YNAB dello stesso account con data nel periodo del file ma senza corrispondenza nel file.</p>
<?php if ($result['ynab_only'] === []): ?>
    <p>Nessuna.</p>
<?php else: ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Data</th><th>Beneficiario</th><th>Note</th><th class="num">Importo</th><th>Stato</th></tr></thead>
        <tbody>
        <?php foreach ($result['ynab_only'] as $t): ?>
            <tr>
                <td class="date"><?= date_it($t['date']) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?><?php if ($t['is_transfer']): ?> <span class="badge">trasferimento</span><?php endif ?></td>
                <td class="muted"><?= esc($t['memo'] ?? '') ?></td>
                <?= view('partials/amount', ['amount' => $t['amount']]) ?>
                <td class="muted"><?= esc($t['cleared'] ?? '') ?><?= $t['approved'] ? '' : ', da approvare' ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
<?php endif ?>
</section>

<details class="group">
    <summary><h3 style="display:inline">✅ Già presenti su YNAB (<?= $summary['matched'] ?>)</h3></summary>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Data file</th><th>Data YNAB</th><th>Descrizione file</th><th>Beneficiario YNAB</th><th class="num">Importo</th><th>Criterio</th></tr></thead>
        <tbody>
        <?php foreach ($result['matched'] as $mt): $r = $mt['row']; $t = $mt['ynab']; ?>
            <tr>
                <td class="date"><?= row_dates($r) ?></td>
                <td class="date"><?= date_it($t['date']) ?><?php if ($mt['date_diff']): ?> <span class="muted">(<?= $mt['date_diff'] ?> gg)</span><?php endif ?></td>
                <td><?= esc(trim($r['payee'] . ' ' . $r['memo'])) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?></td>
                <?= view('partials/amount', ['amount' => $r['amount_milli']]) ?>
                <td class="muted"><?= $mt['method'] === 'import_id' ? 'import_id' : 'importo + data' ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
</details>

<p><a href="<?= site_url('import') ?>">← Nuovo import</a></p>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
document.querySelectorAll('.check-all').forEach(all => all.addEventListener('change', () =>
    document.querySelectorAll('.' + all.dataset.target).forEach(cb => cb.checked = all.checked)));
</script>
<?= $this->endSection() ?>
