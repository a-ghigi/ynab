<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title ?? 'YNAB Import') ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@picocss/pico@2.0.6/css/pico.min.css"
          integrity="sha384-7P0NVe9LPDbUCAF+fH2R8Egwz1uqNH83Ns/bfJY0fN2XCDBMUI2S9gGzIOIRBKsA"
          crossorigin="anonymous" referrerpolicy="no-referrer">
    <style>
        :root { --pico-font-size: 95%; }
        table { font-size: .9em; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        td.date { white-space: nowrap; }
        .neg { color: #c62828; } .pos { color: #2e7d32; }
        .muted { color: var(--pico-muted-color); font-size: .85em; }
        /* help text under a checkbox: Pico styles it only after text inputs */
        .checkbox-help { display: block; margin: calc(var(--pico-spacing) * -.5) 0 var(--pico-spacing); color: var(--pico-muted-color); }
        .badge { display:inline-block; padding:.1em .5em; border-radius:.4em; font-size:.8em; background: var(--pico-secondary-background); color: var(--pico-secondary-inverse); }
        .flash-error { border-left: 4px solid #c62828; padding-left: 1em; }
        .flash-ok { border-left: 4px solid #2e7d32; padding-left: 1em; }
        .summary { display:flex; gap:1rem; flex-wrap:wrap; margin:2rem 0; }
        .summary article { flex:1; min-width:140px; text-align:center; margin:0; }
        .summary strong { font-size:1.8em; display:block; }
        .table-wrap { overflow-x:auto; }
        .group { border: 1px solid var(--pico-muted-border-color); border-radius: var(--pico-border-radius); padding: 1rem 1.25rem; margin: 2rem 0; }
        .group > h3:first-child, .group > summary h3 { margin-top: 0; }
        details.group > summary { margin-bottom: 0; }
        details.group[open] > summary { margin-bottom: 1rem; }
        .row-actions { display: flex; gap: .25rem; margin: 0; white-space: nowrap; }
        .row-actions button, [role=button].small { width: auto; margin: 0; padding: .15em .55em; font-size: .85em; }
        .group-head { display: flex; justify-content: space-between; align-items: baseline; gap: 1rem; flex-wrap: wrap; margin-bottom: var(--pico-typography-spacing-vertical); }
        .group-head > h3 { margin: 0; }
    </style>
</head>
<body>
<header class="container">
    <nav>
        <ul><li><strong>YNAB Import</strong></li></ul>
        <ul>
            <li><a href="<?= site_url('splitwise') ?>">Splitwise</a></li>
            <li><a href="<?= site_url('banks') ?>">Banche</a></li>
            <li><a href="<?= site_url('import') ?>">Importa</a></li>
            <li><a href="<?= site_url('profiles') ?>">Profili</a></li>
            <li><a href="<?= site_url('runs') ?>">Storico</a></li>
        </ul>
    </nav>
</header>
<main class="container">
    <?php if ($e = session()->getFlashdata('error')): ?>
        <p class="flash-error"><?= esc($e) ?></p>
    <?php endif ?>
    <?php if ($errs = session()->getFlashdata('errors')): ?>
        <ul class="flash-error"><?php foreach ((array) $errs as $err): ?><li><?= esc($err) ?></li><?php endforeach ?></ul>
    <?php endif ?>
    <?php if ($m = session()->getFlashdata('message')): ?>
        <p class="flash-ok"><?= esc($m) ?></p>
    <?php endif ?>

    <?= $this->renderSection('content') ?>
</main>
<?= $this->renderSection('scripts') ?>
</body>
</html>
