<?php
/**
 * Table of linked bank accounts with the buttons to order and hide them.
 *
 * @var list<array> $list   accounts in the order shown
 * @var bool        $hidden whether these are the hidden accounts
 * @var bool        $edit   whether to show the buttons
 */
$last = count($list) - 1;
?>
<div class="table-wrap"><table class="striped">
    <thead><tr><th>Banca</th><th>Conto</th><th>IBAN</th><th>Consenso fino al</th><th></th><?php if ($edit): ?><th></th><?php endif ?></tr></thead>
    <tbody>
    <?php foreach ($list as $i => $a): ?>
        <?php
            $until   = $a['valid_until'] ? strtotime($a['valid_until']) : null;
            $expired = $until !== null && $until < time();
            $soon    = $until !== null && ! $expired && $until < time() + 7 * 86400;
        ?>
        <tr>
            <td><?= esc($a['aspsp_name']) ?></td>
            <td><?= esc($a['details'] ?: $a['name'] ?: '—') ?> <span class="muted"><?= esc($a['currency'] ?? '') ?></span></td>
            <td><?= $a['iban'] ? '…' . esc(substr($a['iban'], -4)) : '—' ?></td>
            <td class="date">
                <?= $until ? esc(date('d/m/Y', $until)) : '—' ?>
                <?php if ($expired): ?><span class="badge neg">scaduto: ricollegare</span>
                <?php elseif ($soon): ?><span class="badge">in scadenza</span><?php endif ?>
            </td>
            <td><?php if (! $expired): ?><a href="<?= site_url('import?bank_account_id=' . $a['id']) ?>">Importa</a><?php endif ?></td>
            <?php if ($edit): ?>
            <td>
                <form method="post" action="<?= site_url('banks/accounts/' . $a['id']) ?>" class="row-actions">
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
