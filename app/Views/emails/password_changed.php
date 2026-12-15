<?php
/**
 * Plain text email: no HTML escaping.
 *
 * @var string $appName
 * @var string $when
 * @var string $link
 */
?>
Ciao,

la password di <?= $appName ?> è stata cambiata il <?= $when ?>. Tutte le sessioni aperte sono state chiuse.

Se non l'hai cambiata tu, qualcuno può leggere la tua email: mettila al sicuro e poi chiedi subito un nuovo link da

<?= $link ?>
