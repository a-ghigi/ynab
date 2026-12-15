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
    <div class="group-head">
        <h3>Conti collegati</h3>
        <?php if ($accounts !== [] || $hidden !== []): ?>
            <?php if ($edit): ?>
                <a href="<?= site_url('banks') ?>" role="button" class="secondary outline small">Fine</a>
            <?php else: ?>
                <span>
                    <?php if ($hidden !== []): ?><span class="muted"><?= count($hidden) === 1 ? '1 nascosto' : count($hidden) . ' nascosti' ?></span><?php endif ?>
                    <a href="<?= site_url('banks?edit=1') ?>" role="button" class="secondary outline small">Ordina e nascondi</a>
                </span>
            <?php endif ?>
        <?php endif ?>
    </div>
    <?php if ($accounts === []): ?>
        <p><?= $hidden === [] ? 'Nessun conto collegato.' : 'Tutti i conti collegati sono nascosti.' ?></p>
    <?php else: ?>
        <?php if ($edit): ?>
            <p class="muted">Con le frecce si sceglie l'ordine, che vale anche per il menu "Conto bancario" di Importa. I conti nascosti non compaiono in quel menu.</p>
        <?php endif ?>
        <?= view('banks/_accounts_table', ['list' => $accounts, 'hidden' => false, 'edit' => $edit]) ?>
    <?php endif ?>
</section>

<?php if ($edit && $hidden !== []): ?>
<details class="group" open>
    <summary><h3 style="display:inline">Conti nascosti (<?= count($hidden) ?>)</h3></summary>
    <?= view('banks/_accounts_table', ['list' => $hidden, 'hidden' => true, 'edit' => true]) ?>
</details>
<?php endif ?>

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
                <input type="text" name="code" placeholder="https://…?state=…&amp;code=…" required aria-label="Codice di autorizzazione" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
                <button type="submit" class="secondary">Conferma</button>
            </fieldset>
        </form>
    </details>
</section>
<?php endif ?>
<?= $this->endSection() ?>
