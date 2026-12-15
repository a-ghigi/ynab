<?php
/**
 * Table of import profiles with the buttons to order and hide them.
 *
 * @var list<array> $list   profiles in the order shown
 * @var bool        $hidden whether these are the hidden profiles
 * @var bool        $edit   whether to show the buttons
 */
$last = count($list) - 1;
?>
<div class="table-wrap"><table class="striped">
    <thead><tr><th>Nome</th><th>Tipo</th><th>Data</th><th>Importo</th><th></th><?php if ($edit): ?><th></th><?php endif ?></tr></thead>
    <tbody>
    <?php foreach ($list as $i => $p): ?>
        <tr>
            <td><a href="<?= site_url('profiles/' . $p['id'] . '/edit') ?>"><?= esc($p['name']) ?></a></td>
            <td><?= esc($p['file_type']) ?></td>
            <td><?= esc($p['col_date']) ?> <span class="muted">(<?= esc($p['date_format']) ?>)</span></td>
            <td><?= $p['amount_mode'] === 'single' ? esc($p['col_amount']) : esc($p['col_debit'] . ' / ' . $p['col_credit']) ?><?= $p['invert_sign'] ? ' <span class="badge">segno invertito</span>' : '' ?></td>
            <td>
                <form method="post" action="<?= site_url('profiles/' . $p['id'] . '/delete') ?>" style="margin:0" data-confirm="Eliminare il profilo «<?= esc($p['name'], 'attr') ?>»?">
                    <?= csrf_field() ?>
                    <button type="submit" class="secondary outline" style="padding:.2em .6em;margin:0">Elimina</button>
                </form>
            </td>
            <?php if ($edit): ?>
            <td>
                <form method="post" action="<?= site_url('profiles/' . $p['id'] . '/order') ?>" class="row-actions">
                    <?= csrf_field() ?>
                    <button type="submit" name="action" value="up" class="secondary outline" title="Sposta su" aria-label="Sposta su" <?= $i === 0 ? 'disabled' : '' ?>>↑</button>
                    <button type="submit" name="action" value="down" class="secondary outline" title="Sposta giù" aria-label="Sposta giù" <?= $i === $last ? 'disabled' : '' ?>>↓</button>
                    <?php if ($hidden): ?>
                        <button type="submit" name="action" value="show" class="secondary outline">Mostra</button>
                    <?php else: ?>
                        <button type="submit" name="action" value="hide" class="secondary outline">Nascondi</button>
                    <?php endif ?>
                </form>
            </td>
            <?php endif ?>
        </tr>
    <?php endforeach ?>
    </tbody>
</table></div>
