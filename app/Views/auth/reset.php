<?php
/**
 * @var string $email
 * @var int    $minLength
 * @var int    $maxLength
 */
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<article class="auth-box">
    <h2>Nuova password</h2>
    <form method="post" action="<?= site_url('password/reset') ?>">
        <?= csrf_field() ?>
        <!-- lets the password manager save the new password for the right account -->
        <input type="email" name="email" value="<?= esc($email, 'attr') ?>" autocomplete="username" hidden readonly>
        <p>Account: <strong><?= esc($email) ?></strong></p>
        <label>Nuova password
            <input type="password" name="password" required minlength="<?= $minLength ?>" maxlength="<?= $maxLength ?>"
                   autocomplete="new-password" aria-describedby="password-help" autofocus>
            <small id="password-help">Almeno <?= $minLength ?> caratteri. Meglio una frase lunga o una password generata dal password manager.</small>
        </label>
        <label>Ripeti la nuova password
            <input type="password" name="password_confirm" required minlength="<?= $minLength ?>" maxlength="<?= $maxLength ?>" autocomplete="new-password">
        </label>
        <button type="submit">Cambia password</button>
    </form>
    <p class="muted">Dopo il cambio vengono chiuse tutte le sessioni aperte, anche quelle con "Mantieni l'accesso".</p>
</article>
<?= $this->endSection() ?>
