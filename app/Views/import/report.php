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
$needsConfirm = static fn (array $tx): bool => \App\Libraries\Import\ReconcileService::statusChanges($tx) !== [];
$toClear   = array_filter($result['matched'], static fn ($mt) => $needsConfirm($mt['ynab']));
$canCommit = ! $committed && ($insertableCount > 0 || $toMove !== [] || $toClear !== []);
// marked by the last commit: the earlier ones are listed with their own counts above
$cleared   = (int) (end($commits)['cleared'] ?? 0);
// reconciled transactions are already settled against an earlier statement: hidden until asked for
$isReconciled   = static fn (array $tx): bool => ($tx['cleared'] ?? null) === 'reconciled';
$reconciledOnly = count(array_filter($result['ynab_only'], $isReconciled));
// rows in another currency: their EUR amount is typed in before creating them
$foreign        = static fn (array $r): bool => ! empty($r['currency']);
// rows that may already be on YNAB with another date: left unselected (no key in runs analyzed before the check)
$duplicateCount = count(array_filter($result['missing'], static fn ($m) => ! empty($m['duplicate']) && $m['insertable']));
$foreignMissing = count(array_filter($result['missing'], static fn ($m) => $foreign($m['row']) && $m['insertable']));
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
    <article><strong><?= $summary['rows'] ?></strong><?= $summary['rows'] === 1 ? 'movimento' : 'movimenti' ?> nel file</article>
    <article><strong><?= $summary['matched'] ?></strong>già su YNAB</article>
    <?php if ($holding): ?><article><strong><?= count($toMove) ?></strong>da spostare da <?= esc($holding) ?></article><?php endif ?>
    <article><strong><?= $summary['missing'] ?></strong><?= $committed ? ($summary['missing'] === 1 ? 'creato' : 'creati') : 'da creare' ?> su YNAB</article>
    <article><strong><?= $summary['ynab_only'] ?></strong>solo su YNAB</article>
</div>

<?php foreach ($commits as $commit): ?>
    <article>
        <strong>Conferma del <?= esc($commit['committed_at']) ?>:</strong>
        <?= plural($commit['created'], 'movimento creato', 'movimenti creati') ?> su YNAB<?php if ($commit['duplicate_import_ids']): ?>, <?= plural(count($commit['duplicate_import_ids']), 'già presente', 'già presenti') ?> (import_id duplicato)<?php endif ?><?php if (! empty($commit['moved'])): ?>, <?= plural($commit['moved'], 'spostato', 'spostati') ?> da <?= esc($holding ?? 'account di appoggio') ?><?php endif ?><?php if (! empty($commit['cleared'])): ?>, <?= plural($commit['cleared'], 'marcato cleared e approvato', 'marcati cleared e approvati') ?><?php endif ?><?php if (! empty($commit['unlinked'])): ?>, <?= plural($commit['unlinked'], "creato senza import_id (YNAB l'avrebbe fuso con un movimento inserito a mano)", 'creati senza import_id (YNAB li avrebbe fusi con un movimento inserito a mano)') ?><?php endif ?>.
        <?php if (! empty($commit['move_failed_ids'])): ?>
            <p class="flash-error"><?= plural(count($commit['move_failed_ids']), 'movimento non risulta spostato', 'movimenti non risultano spostati') ?> da YNAB: controllali a mano nell'account <?= esc($holding ?? '') ?>.</p>
        <?php endif ?>
        <?php if (! empty($commit['clear_failed_ids'])): ?>
            <p class="flash-error"><?= plural(count($commit['clear_failed_ids']), 'movimento non risulta marcato cleared e approvato', 'movimenti non risultano marcati cleared e approvati') ?> da YNAB: controllali a mano.</p>
        <?php endif ?>
    </article>
<?php endforeach ?>

<?php if ($result['warnings']): ?>
    <details>
        <summary><?= count($result['warnings']) ?> righe del file ignorate</summary>
        <ul class="muted"><?php foreach ($result['warnings'] as $w): ?><li><?= esc($w) ?></li><?php endforeach ?></ul>
    </details>
<?php endif ?>

<form method="post" id="commit-form" action="<?= site_url('import/' . $run['id'] . '/commit') ?>" data-confirm="Applicare su YNAB i movimenti selezionati?">
    <?= csrf_field() ?>

<?php if ($holding): ?>
<section class="group">
    <h3>↪️ Da spostare da <?= esc($holding) ?> (<?= count($toMove) ?>)</h3>
    <p class="muted">Movimenti del file trovati in <?= esc($holding) ?> con flag rosso: invece di crearne di nuovi, la transazione esistente, anche se è un trasferimento, viene spostata su <?= esc($run['account_name']) ?>, perde il flag rosso e, se non lo è già, viene marcata cleared e approvata (categoria e note restano invariate).</p>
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
                <td><?php if (! $committed): ?><input type="checkbox" name="move[]" value="<?= $r['index'] ?>" checked class="move-cb" aria-labelledby="move-<?= $r['index'] ?>-date move-<?= $r['index'] ?>-desc"><?php endif ?></td>
                <td class="date" id="move-<?= $r['index'] ?>-date"><?= row_dates($r) ?></td>
                <td class="date"><?= date_it($t['date']) ?><?php if ($mv['date_diff']): ?> <span class="muted">(<?= $mv['date_diff'] ?> gg)</span><?php endif ?></td>
                <td id="move-<?= $r['index'] ?>-desc"><?= esc(trim($r['payee'] . ' ' . $r['memo'])) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?></td>
                <td class="muted"><?= esc($t['memo'] ?? '') ?></td>
                <?= view('partials/amount', ['amount' => $r['amount_milli']], ['saveData' => false]) ?>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</section>
<?php endif ?>

<section class="group">
    <h3>➕ <?= $committed ? 'Creati su YNAB' : 'Da creare su YNAB' ?> (<?= $summary['missing'] ?>)</h3>
    <?php if ($result['missing'] === []): ?>
        <p>Nessuno: tutti i movimenti del file sono già su YNAB<?= $toMove !== [] ? ' o da spostare' : '' ?>.</p>
    <?php else: ?>
    <?php if (! $committed && $duplicateCount > 0): ?>
        <p class="muted">⚠ <?= plural($duplicateCount, 'possibile duplicato non selezionato', 'possibili duplicati non selezionati') ?>: su YNAB c'è già una transazione con lo stesso importo e una descrizione simile, ma con data oltre la tolleranza. Seleziona il movimento solo se è davvero un'altra spesa.</p>
    <?php endif ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed && $insertableCount): ?><input type="checkbox" class="check-all" data-target="row-cb"<?= $duplicateCount > 0 ? '' : ' checked' ?> aria-label="Seleziona tutti"><?php endif ?></th>
            <th>Data</th><th>Beneficiario</th><th>Note</th><th class="num">Importo</th><th>Riga</th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['missing'] as $m): $r = $m['row']; $dup = $committed ? null : ($m['duplicate'] ?? null); ?>
            <tr>
                <td>
                    <?php if (! $committed && $m['insertable']): ?>
                        <input type="checkbox" name="rows[]" value="<?= $r['index'] ?>"<?= $foreign($r) || $dup ? '' : ' checked' ?> class="row-cb" id="row-<?= $r['index'] ?>-cb" aria-labelledby="row-<?= $r['index'] ?>-date row-<?= $r['index'] ?>-payee row-<?= $r['index'] ?>-memo">
                    <?php elseif (! $m['insertable']): ?>
                        <span title="<?= esc($m['reason'] ?? '', 'attr') ?>">⛔</span>
                    <?php endif ?>
                </td>
                <td class="date" id="row-<?= $r['index'] ?>-date"><?= row_dates($r) ?></td>
                <td id="row-<?= $r['index'] ?>-payee"><?= esc($r['payee']) ?></td>
                <td class="muted" id="row-<?= $r['index'] ?>-memo"><?= esc($r['memo']) ?><?php if ($m['reason']): ?><br><em><?= esc($m['reason']) ?></em><?php endif ?><?php if ($dup): ?><br><span class="neg">⚠ possibile duplicato</span> di «<?= esc($dup['ynab']['payee_name'] ?? '') ?>» del <?= date_it($dup['ynab']['date']) ?> (<?= $dup['date_diff'] ?> gg<?= $isReconciled($dup['ynab']) ? ', riconciliata' : '' ?>)<?php endif ?></td>
                <?php if ($foreign($r) && ! $committed && $m['insertable']): ?>
                    <?= view('partials/amount', ['amount' => $r['amount_milli'], 'currency' => $r['currency'], 'extra' =>
                        '<input type="text" name="amounts[' . $r['index'] . ']" inputmode="decimal" pattern="\\s*[0-9]+([.,][0-9]{1,2})?\\s*" title="Importo in EUR, con virgola o punto per i decimali (es. 62,94)" placeholder="EUR" autocomplete="off"'
                        . ' class="eur-amount" data-cb="row-' . $r['index'] . '-cb" aria-label="Importo in EUR di ' . esc($r['payee'], 'attr') . '" aria-describedby="foreign-help">'], ['saveData' => false]) ?>
                <?php else: ?>
                    <?= view('partials/amount', ['amount' => $r['amount_milli'], 'currency' => $r['currency'] ?? null], ['saveData' => false]) ?>
                <?php endif ?>
                <td class="muted"><?= $r['line'] ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php if (! $committed && $foreignMissing > 0): ?>
        <p class="muted" id="foreign-help"><small>Per i movimenti in altra valuta la banca non fornisce il controvalore: scrivi l'importo in EUR addebitato, senza segno, con virgola o punto per i decimali (es. 62,94) e il movimento viene selezionato.</small></p>
    <?php endif ?>
    <?php endif ?>
</section>

    <?php if ($canCommit): ?>
        <button type="submit">Conferma su YNAB i selezionati</button>
        <?php if ($toClear !== []): ?><p class="muted">Include i movimenti da marcare cleared e approvare selezionati in «Già presenti su YNAB».</p><?php endif ?>
    <?php endif ?>
</form>

<section class="group hide-reconciled" id="ynab-only">
<div class="group-head">
    <h3>⚠️ Solo su YNAB (<?= $summary['ynab_only'] ?>)</h3>
    <?php if ($reconciledOnly > 0): ?>
        <button type="button" class="link toggle-reconciled" style="margin:0" aria-controls="ynab-only" aria-expanded="false"
            data-show="Mostra <?= esc(plural($reconciledOnly, 'riconciliata', 'riconciliate'), 'attr') ?>"
            data-hide="Nascondi <?= esc(plural($reconciledOnly, 'riconciliata', 'riconciliate'), 'attr') ?>">Mostra <?= esc(plural($reconciledOnly, 'riconciliata', 'riconciliate')) ?></button>
    <?php endif ?>
</div>
<p class="muted">Transazioni YNAB dello stesso account con data nel periodo del file ma senza corrispondenza nel file.</p>
<?php if ($result['ynab_only'] === []): ?>
    <p>Nessuna.</p>
<?php else: ?>
    <?php if ($reconciledOnly === count($result['ynab_only'])): ?><p class="only-reconciled">Nessuna, a parte le riconciliate.</p><?php endif ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Data</th><th>Beneficiario</th><th>Note</th><th class="num">Importo</th><th>Stato</th></tr></thead>
        <tbody>
        <?php foreach ($result['ynab_only'] as $t): ?>
            <tr<?= $isReconciled($t) ? ' class="reconciled"' : '' ?>>
                <td class="date"><?= date_it($t['date']) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?><?php if ($t['is_transfer']): ?> <span class="badge">trasferimento</span><?php endif ?></td>
                <td class="muted"><?= esc($t['memo'] ?? '') ?></td>
                <?= view('partials/amount', ['amount' => $t['amount']], ['saveData' => false]) ?>
                <td class="muted"><?= esc($t['cleared'] ?? '') ?><?= $t['approved'] ? '' : ', da approvare' ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
<?php endif ?>
</section>

<details class="group"<?= $toClear !== [] && ! $committed ? ' open' : '' ?>>
    <summary><h3 style="display:inline">✅ Già presenti su YNAB (<?= $summary['matched'] ?>)</h3><?php if ($committed && $cleared > 0): ?> <span class="muted">· <?= plural($cleared, 'marcato cleared e approvato', 'marcati cleared e approvati') ?></span><?php elseif (! $committed && $toClear !== []): ?> <span class="muted">· <?= count($toClear) ?> da marcare cleared e approvare</span><?php endif ?></summary>
    <?php if ($toClear !== []): ?>
        <p class="muted">Alla conferma, i movimenti selezionati vengono marcati <em>cleared</em> (se ora <em>uncleared</em>) e approvati: l'estratto conto li conferma. I <em>reconciled</em> restano tali.</p>
    <?php endif ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr>
            <th><?php if (! $committed && $toClear !== []): ?><input type="checkbox" class="check-all" data-target="clear-cb" checked aria-label="Seleziona tutti"><?php endif ?></th>
            <th>Data valuta</th><th>Data YNAB</th><th>Descrizione file</th><th>Beneficiario YNAB</th><th class="num">Importo</th><th>Stato YNAB</th><th>Criterio</th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['matched'] as $mt): $r = $mt['row']; $t = $mt['ynab']; ?>
            <tr>
                <td><?php if (! $committed && $needsConfirm($t)): ?><input type="checkbox" form="commit-form" name="clear[]" value="<?= $r['index'] ?>" checked class="clear-cb" aria-labelledby="clear-<?= $r['index'] ?>-date clear-<?= $r['index'] ?>-desc"><?php endif ?></td>
                <td class="date" id="clear-<?= $r['index'] ?>-date"><?= row_dates($r, 'Data op.') ?></td>
                <td class="date"><?= date_it($t['date']) ?><?php if ($mt['date_diff']): ?> <span class="muted">(<?= $mt['date_diff'] ?> gg)</span><?php endif ?></td>
                <td id="clear-<?= $r['index'] ?>-desc"><?= esc(trim($r['payee'] . ' ' . $r['memo'])) ?></td>
                <td><?= esc($t['payee_name'] ?? '') ?></td>
                <?= view('partials/amount', $foreign($r)
                    ? ['amount' => $r['amount_milli'], 'currency' => $r['currency'], 'extra' => '<br><span class="muted">' . milli((int) $t['amount']) . ' su YNAB</span>']
                    : ['amount' => $r['amount_milli']], ['saveData' => false]) ?>
                <td class="muted"><?= esc($t['cleared'] ?? '') ?><?= ($t['approved'] ?? null) === false ? ', da approvare' : '' ?></td>
                <td class="muted"><?= $mt['method'] === 'import_id' ? 'import_id' : 'importo + data' ?><?php if ($mt['method'] === 'import_id' && $mt['date_diff'] > (int) $run['tolerance_days']): ?> <span class="neg" title="Data oltre la tolleranza: YNAB può aver fuso il movimento importato con un altro dello stesso importo. Controlla beneficiario e data su YNAB.">⚠ da verificare</span><?php endif ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
</details>

<?php if (($run['source'] ?? null) === \App\Models\ImportRunModel::SOURCE_BANK): ?>
<p><a href="<?= site_url('banks') ?>">← Banche</a></p>
<?php else: ?>
<p><a href="<?= site_url(empty($run['profile_id']) ? 'import' : 'import?profile_id=' . (int) $run['profile_id']) ?>">← Nuovo import</a></p>
<?php endif ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
document.querySelectorAll('.check-all').forEach(all => all.addEventListener('change', () =>
    document.querySelectorAll('.' + all.dataset.target).forEach(cb => cb.checked = all.checked)));
document.querySelectorAll('.eur-amount').forEach(input => input.addEventListener('input', () => {
    const cb = document.getElementById(input.dataset.cb);
    if (cb) cb.checked = input.value !== '';
}));
document.querySelectorAll('.toggle-reconciled').forEach(btn => btn.addEventListener('click', () => {
    const hidden = document.getElementById(btn.getAttribute('aria-controls')).classList.toggle('hide-reconciled');
    btn.setAttribute('aria-expanded', String(! hidden));
    btn.textContent = hidden ? btn.dataset.show : btn.dataset.hide;
}));
</script>
<?= $this->endSection() ?>
