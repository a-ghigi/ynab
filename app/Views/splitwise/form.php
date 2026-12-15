<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Importa da Splitwise</h2>

<?php if ($error): ?>
    <p class="flash-error"><?= esc($error) ?></p>
<?php endif ?>

<?php if (! $complete): ?>
    <p>Splitwise non è ancora configurato. <a href="<?= site_url('splitwise/settings') ?>">Scegli plan, conti e gruppi</a> da importare.</p>
<?php else: ?>
    <p>
        Conto sorgente <strong><?= esc($accounts['src_account_id'] ?? '') ?></strong>,
        conto Splitwise <strong><?= esc($accounts['sw_account_id'] ?? '') ?></strong>,
        gruppi <strong><?= esc(implode(', ', $groups)) ?></strong>
        · <a href="<?= site_url('splitwise/settings') ?>">modifica</a>
    </p>
    <form method="post" action="<?= site_url('splitwise/analyze') ?>">
        <?= csrf_field() ?>
        <label for="since">Spese create o modificate dal giorno</label>
        <input type="date" name="since" value="<?= esc(old('since') ?? $since, 'attr') ?>" id="since" max="<?= date('Y-m-d') ?>" required aria-describedby="since-help">
        <small id="since-help">Conta il giorno in cui la spesa è stata inserita o modificata su Splitwise, non la sua data: si leggono anche le spese con data precedente. Di default è il giorno dell'ultima analisi. Le spese già su YNAB vengono riconosciute e non si duplicano.</small>
        <button type="submit">Analizza</button>
    </form>
<?php endif ?>
<?= $this->endSection() ?>
