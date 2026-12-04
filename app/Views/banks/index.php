<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Banche</h2>
<p class="muted">Conti letti tramite <a href="https://enablebanking.com" target="_blank" rel="noopener">Enable Banking</a>: i movimenti si importano da <a href="<?= site_url('import') ?>">Importa</a> scegliendo "Conto bancario".</p>

<?php if (! $configured): ?>
    <p class="flash-error">Enable Banking non è configurato: impostare <code>enablebanking.appId</code> nel file <code>.env</code> e mettere la chiave privata in <code><?= esc($config->keyPath()) ?></code> (o indicarne il percorso con <code>enablebanking.keyFile</code>).</p>
<?php endif ?>

<?php if ($apiError): ?>
    <p class="flash-error"><?= esc($apiError) ?></p>
<?php endif ?>

<section class="group">
    <h3>Conti collegati</h3>
    <?php if ($accounts === []): ?>
        <p>Nessun conto collegato.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="striped">
        <thead><tr><th>Banca</th><th>Conto</th><th>IBAN</th><th>Consenso fino al</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($accounts as $a): ?>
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
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
    <?php endif ?>
</section>

<?php if ($configured): ?>
<section class="group">
    <h3>Collega una banca</h3>
    <p class="muted">Si apre il sito della banca per autorizzare la lettura di conti e movimenti (fino a 90 giorni). Al termine la banca rimanda a <code><?= esc($config->redirect()) ?></code>, che deve coincidere con l'URL di redirect registrato sull'applicazione Enable Banking. Ricollegando una banca già presente, i conti mantengono le impostazioni.</p>
    <form method="post" action="<?= site_url('banks/auth') ?>">
        <?= csrf_field() ?>
        <fieldset role="group">
            <?php if ($banks !== []): ?>
                <select name="bank" required aria-label="Banca">
                    <?php foreach ($banks as $b): ?>
                        <option value="<?= esc($b['name'], 'attr') ?>" <?= $b['name'] === $defaultBank ? 'selected' : '' ?>><?= esc($b['name']) ?></option>
                    <?php endforeach ?>
                </select>
            <?php else: ?>
                <input type="text" name="bank" value="<?= esc($defaultBank, 'attr') ?>" required aria-label="Banca">
            <?php endif ?>
            <button type="submit">Collega</button>
        </fieldset>
    </form>

    <details <?= $pasteOpen ? 'open' : '' ?>>
        <summary class="muted">Il redirect non torna all'app?</summary>
        <?php if ($pasteOpen): ?>
            <p><strong>La banca rimanda a <code><?= esc($config->redirect()) ?></code>, che non è l'indirizzo di questa app:</strong> dopo l'autorizzazione la pagina darà errore. Copia l'URL dalla barra degli indirizzi e incollalo qui subito, perché il codice scade in pochi minuti.</p>
        <?php endif ?>
        <p class="muted">Copia dalla barra degli indirizzi l'URL a cui la banca ti ha rimandato (o solo il valore di <code>code=</code>) e incollalo qui.</p>
        <form method="post" action="<?= site_url('banks/code') ?>">
            <?= csrf_field() ?>
            <fieldset role="group">
                <input type="text" name="code" placeholder="https://…?state=…&amp;code=…" required aria-label="Codice di autorizzazione">
                <button type="submit" class="secondary">Conferma</button>
            </fieldset>
        </form>
    </details>
</section>
<?php endif ?>
<?= $this->endSection() ?>
