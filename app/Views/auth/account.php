<?php
/** @var array{id: int, email: string} $user */
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Account</h2>
<p>Hai fatto l'accesso come <strong><?= esc($user['email']) ?></strong>.</p>

<section class="group">
    <h3>Password</h3>
    <p>Per cambiare la password ti mandiamo un link a <?= esc($user['email']) ?>. Il link vale <?= (int) config('Auth')->resetMinutes ?> minuti e funziona una volta sola.
        Dopo il cambio vengono chiuse tutte le sessioni, anche questa.</p>
    <form method="post" action="<?= site_url('account/password') ?>">
        <?= csrf_field() ?>
        <button type="submit">Inviami il link</button>
    </form>
</section>

<section class="group">
    <h3>Esci</h3>
    <p>Esci da questo dispositivo. Se avevi scelto "Mantieni l'accesso", qui non vale più.</p>
    <form method="post" action="<?= site_url('logout') ?>">
        <?= csrf_field() ?>
        <button type="submit" class="secondary">Esci</button>
    </form>
</section>
<?= $this->endSection() ?>
