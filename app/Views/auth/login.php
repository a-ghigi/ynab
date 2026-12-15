<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<article class="auth-box">
    <h2>Accedi</h2>
    <form method="post" action="<?= site_url('login') ?>">
        <?= csrf_field() ?>
        <label>Email
            <input type="email" name="email" value="<?= esc(old('email') ?? '', 'attr') ?>" required maxlength="254"
                   autocomplete="username" autocapitalize="none" spellcheck="false" autofocus>
        </label>
        <label>Password
            <input type="password" name="password" required maxlength="<?= (int) config('Auth')->passwordMaxLength ?>" autocomplete="current-password">
        </label>
        <label><input type="checkbox" name="remember" value="1" <?= old('remember') === '1' ? 'checked' : '' ?>> Mantieni l'accesso</label>
        <small class="checkbox-help">Resti collegato su questo dispositivo per <?= (int) config('Auth')->rememberDays ?> giorni. Non usarlo su un computer condiviso.</small>
        <button type="submit">Accedi</button>
    </form>
    <p><a href="<?= site_url('password/forgot') ?>">Password dimenticata?</a></p>
</article>
<?= $this->endSection() ?>
