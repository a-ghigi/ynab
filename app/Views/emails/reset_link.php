<?php
/**
 * Plain text email: no HTML escaping.
 *
 * @var string $appName
 * @var string $link
 * @var int    $minutes
 * @var string $ip
 */
?>
Ciao,

è stato chiesto di cambiare la password di <?= $appName ?> (richiesta dall'indirizzo IP <?= $ip ?>).

Per scegliere la nuova password apri questo link entro <?= $minutes ?> minuti:

<?= $link ?>


Il link funziona una volta sola.

Se non hai fatto tu la richiesta, ignora questa email: la password resta quella di prima.
