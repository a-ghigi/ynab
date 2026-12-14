<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Profili di import</h2>
<p class="muted">Un profilo descrive il formato del file esportato da una banca o carta (colonne, formato date e importi).</p>
<p><a href="<?= site_url('profiles/new') ?>" role="button">Nuovo profilo</a></p>
<?php if ($profiles !== [] || $hidden !== []): ?>
<section class="group">
    <div class="group-head">
        <h3>Profili</h3>
        <?php if ($edit): ?>
            <a href="<?= site_url('profiles') ?>" role="button" class="secondary outline small">Fine</a>
        <?php else: ?>
            <span>
                <?php if ($hidden !== []): ?><span class="muted"><?= count($hidden) === 1 ? '1 nascosto' : count($hidden) . ' nascosti' ?></span><?php endif ?>
                <a href="<?= site_url('profiles?edit=1') ?>" role="button" class="secondary outline small">Ordina e nascondi</a>
            </span>
        <?php endif ?>
    </div>
    <?php if ($profiles === []): ?>
        <p>Tutti i profili sono nascosti.</p>
    <?php else: ?>
        <?php if ($edit): ?>
            <p class="muted">Con le frecce si sceglie l'ordine, che vale anche per il menu "Profilo file" di Importa. I profili nascosti non compaiono in quel menu.</p>
        <?php endif ?>
        <?= view('profiles/_table', ['list' => $profiles, 'hidden' => false, 'edit' => $edit]) ?>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($edit && $hidden !== []): ?>
<details class="group" open>
    <summary><h3 style="display:inline">Profili nascosti (<?= count($hidden) ?>)</h3></summary>
    <?= view('profiles/_table', ['list' => $hidden, 'hidden' => true, 'edit' => true]) ?>
</details>
<?php endif ?>
<?= $this->endSection() ?>
