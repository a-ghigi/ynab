<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<article class="auth-box">
    <h2>Password dimenticata</h2>
    <p>Scrivi l'indirizzo email con cui accedi: ti mandiamo un link per scegliere una nuova password. Il link vale <?= (int) config('Auth')->resetMinutes ?> minuti e funziona una volta sola.</p>
    <form method="post" action="<?= site_url('password/forgot') ?>">
        <?= csrf_field() ?>
        <label>Email
            <input type="email" name="email" value="<?= esc(old('email') ?? '', 'attr') ?>" required maxlength="254"
                   autocomplete="username" autocapitalize="none" spellcheck="false" autofocus>
        </label>
        <button type="submit">Invia il link</button>
    </form>
    <p><a href="<?= site_url('login') ?>">Torna all'accesso</a></p>
</article>
<?= $this->endSection() ?>
