<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Storico import</h2>
<?php if ($runs === []): ?>
    <p>Nessun import eseguito.</p>
<?php else: ?>
<div class="table-wrap"><table class="striped">
    <thead><tr><th>#</th><th>Data</th><th>Origine</th><th>Profilo</th><th>Account</th><th>Periodo</th><th>Stato</th><th class="num">Creati</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $r): ?>
        <tr>
            <td><a href="<?= site_url((($r['source'] ?? 'file') === 'splitwise' ? 'splitwise/' : 'import/') . $r['id']) ?>"><?= $r['id'] ?></a></td>
            <td class="date"><?= esc($r['created_at']) ?></td>
            <td><?= esc($r['filename']) ?></td>
            <td><?= esc($r['profile_name'] ?? (($r['source'] ?? 'file') === 'bank' ? 'Enable Banking' : '—')) ?></td>
            <td><?= esc($r['account_name']) ?></td>
            <td class="date"><?= date_it($r['date_from']) ?> – <?= date_it($r['date_to']) ?></td>
            <td><?= $r['status'] === 'committed' ? 'confermato' : 'analizzato' ?></td>
            <td class="num"><?= (int) $r['created_count'] ?></td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table></div>
<?php endif ?>
<?= $this->endSection() ?>
