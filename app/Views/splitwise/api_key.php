<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Splitwise: API key mancante</h2>

<p class="flash-error">Per leggere le spese da Splitwise serve la tua API key personale. Finché non è impostata, l'import Splitwise non è disponibile.</p>

<section class="group">
    <h3>1. Recupera l'API key</h3>
    <ol>
        <li>Accedi a Splitwise e apri <a href="https://secure.splitwise.com/apps" target="_blank" rel="noopener">secure.splitwise.com/apps</a>.</li>
        <li>Clicca <strong>Register your application</strong>.</li>
        <li>Compila <em>Application name</em> (es. <code>YNAB import</code>), <em>Description</em> e <em>Homepage URL</em> (va bene anche <code><?= esc(base_url()) ?></code>), accetta i termini e clicca <strong>Register and get API key</strong>.</li>
        <li>Nella pagina dell'applicazione copia il valore di <strong>API key</strong>. Se non c'è, clicca <strong>Generate API key</strong>.</li>
    </ol>
    <p class="muted">L'API key dà accesso in lettura e scrittura al tuo account Splitwise: tienila riservata. Questa app la usa solo in lettura.</p>
</section>

<section class="group">
    <h3>2. Aggiungila al file <code>.env</code></h3>
    <p>
        Apri <code><?= esc($envPath) ?></code>
        <?php if (! $envExists): ?>
            <br><em>Il file non esiste ancora: crealo copiando il modello, per esempio con <code>cp env .env</code> nella cartella del progetto.</em>
        <?php endif ?>
        e aggiungi la riga:
    </p>
    <pre><code>splitwise.apiKey = la-tua-api-key</code></pre>
</section>

<section class="group">
    <h3>3. Ricarica questa pagina</h3>
    <p>Il file <code>.env</code> viene riletto a ogni richiesta: non serve riavviare nulla.</p>
    <a href="<?= current_url() ?>" role="button">Ho aggiunto l'API key, ricarica</a>
</section>
<?= $this->endSection() ?>
