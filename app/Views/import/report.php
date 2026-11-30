<?php
/** @var array $run */
$result    = $run['result_json'];
$summary   = $result['summary'];
$committed = $run['status'] === 'committed';
$commit    = $result['commit'] ?? null;
$insertableCount = count(array_filter($result['missing'], static fn ($m) => $m['insertable']));
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<hgroup>
    <h2>Import #<?= $run['id'] ?> – <?= esc($run['filename']) ?></h2>
    <p>
        Account <strong><?= esc($run['account_name']) ?></strong>,
        periodo <?= date_it($run['date_from']) ?> – <?= date_it($run['date_to']) ?>,
        tolleranza ±<?= $run['tolerance_days'] ?> gg
        <?php if ($committed): ?><span class="badge">confermato</span><?php endif ?>
    </p>
</hgroup>

<div class="summary">
    <article><strong><?= $summary['rows'] ?></strong>movimenti nel file</article>
    <article><strong><?= $summary['matched'] ?></strong>già su YNAB</article>
    <article><strong><?= $summary['missing'] ?></strong>mancanti su YNAB</article>
    <article><strong><?= $summary['ynab_only'] ?></strong>solo su YNAB</article>
</div>

<?php if ($commit): ?>
    <article>
        <strong>Inserimento del <?= esc($commit['committed_at']) ?>:</strong>
        <?= $commit['created'] ?> movimenti creati su YNAB
        <?php if ($commit['duplicate_import_ids']): ?>, <?= count($commit['duplicate_import_ids']) ?> già presenti (import_id duplicato)<?php endif ?>.
    </article>
<?php endif ?>

<?php if ($result['warnings']): ?>
    <details>
        <summary><?= count($result['warnings']) ?> righe del file ignorate</summary>
        <ul class="muted"><?php foreach ($result['warnings'] as $w): ?><li><?= esc($w) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>

<h3>➕ Mancanti su YNAB (<?= $summary['missing'] ?>)</h3>
<?php if ($result['missing'] === []): ?>
    <p>Tutti i movimenti del file sono già presenti su YNAB.</p>
<?php else: ?>
<form method="post" action="<?= site_url('import/' . $run['id'] . '/commit') ?>">
    <?= csrf_field() ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed && $insertableCount): ?><input type="checkbox" id="all" checked aria-label="Seleziona tutti"><?php endif ?></th>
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
                <td class="date"><?= date_it($r['date']) ?></td>
                <td><?= esc($r['payee']) ?></td>
                <td class="muted"><?= esc($r['memo']) ?><?php if ($m['reason']): ?><br><em><?= esc($m['reason']) ?></em><?php endif ?></td>
                <?= view('partials/amount', ['amount' => $r['amount_milli']]) ?>
                <td class="muted"><?= $r['line'] ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php if (! $committed && $insertableCount): ?>
        <button type="submit" onclick="return confirm('Inserire su YNAB i movimenti selezionati?')">Inserisci i selezionati su YNAB</button>
    <?php endif ?>
</form>
<?php endif ?>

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

<details>
    <summary><h3 style="display:inline">✅ Già presenti su YNAB (<?= $summary['matched'] ?>)</h3></summary>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Data file</th><th>Data YNAB</th><th>Descrizione file</th><th>Beneficiario YNAB</th><th class="num">Importo</th><th>Criterio</th></tr></thead>
        <tbody>
        <?php foreach ($result['matched'] as $mt): $r = $mt['row']; $t = $mt['ynab']; ?>
            <tr>
                <td class="date"><?= date_it($r['date']) ?></td>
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
const all = document.getElementById('all');
if (all) all.addEventListener('change', () => document.querySelectorAll('.row-cb').forEach(cb => cb.checked = all.checked));
</script>
<?= $this->endSection() ?>
