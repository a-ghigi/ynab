<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Profili di import</h2>
<p class="muted">Un profilo descrive il formato del file esportato da una banca o carta (colonne, formato date e importi).</p>
<p><a href="<?= site_url('profiles/new') ?>" role="button">Nuovo profilo</a></p>
<?php if ($profiles): ?>
<table class="striped">
    <thead><tr><th>Nome</th><th>Tipo</th><th>Data</th><th>Importo</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($profiles as $p): ?>
        <tr>
            <td><a href="<?= site_url('profiles/' . $p['id'] . '/edit') ?>"><?= esc($p['name']) ?></a></td>
            <td><?= esc($p['file_type']) ?></td>
            <td><?= esc($p['col_date']) ?> <span class="muted">(<?= esc($p['date_format']) ?>)</span></td>
            <td><?= $p['amount_mode'] === 'single' ? esc($p['col_amount']) : esc($p['col_debit'] . ' / ' . $p['col_credit']) ?><?= $p['invert_sign'] ? ' <span class="badge">segno invertito</span>' : '' ?></td>
            <td>
                <form method="post" action="<?= site_url('profiles/' . $p['id'] . '/delete') ?>" style="margin:0" onsubmit="return confirm('Eliminare il profilo?')">
                    <?= csrf_field() ?>
                    <button type="submit" class="secondary outline" style="padding:.2em .6em;margin:0">Elimina</button>
                </form>
            </td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>
<?php endif ?>
<?= $this->endSection() ?>
