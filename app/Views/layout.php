<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title ?? 'YNAB Import') ?></title>
    <link rel="icon" href="<?= base_url('favicon.ico') ?>" sizes="48x48">
    <link rel="icon" href="<?= base_url('favicon.svg') ?>" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= base_url('apple-touch-icon.png') ?>">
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
        /* help text under a checkbox: Pico styles it only after text inputs; indented to the label text (box 1.25em + gap .5em + the space before the text) */
        .checkbox-help { display: block; margin: calc(var(--pico-spacing) * -.5) 0 var(--pico-spacing); padding-inline-start: 2rem; color: var(--pico-muted-color); }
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
        /* a button that looks like a small link (actions next to a field) */
        button.link { all: unset; display: block; width: fit-content; margin: calc(var(--pico-spacing) * -.75) 0 var(--pico-spacing); cursor: pointer; color: var(--pico-primary); font-size: .875em; }
        button.link:hover { text-decoration: underline; }
        button.link:focus-visible { outline: 2px solid var(--pico-primary-focus); outline-offset: 2px; }
        button.link[aria-busy=true] { cursor: progress; opacity: .6; }
        /* a checkbox in a .grid next to text inputs: lined up with their bottom edge */
        .grid > .grid-check { align-self: end; margin-bottom: calc(var(--pico-spacing) + .5em); }
        .field-error:empty { margin: 0; }
        .field-error { display: block; color: #c62828; margin-bottom: var(--pico-spacing); }
        dialog:modal { overscroll-behavior: contain; }
        dialog::backdrop { overflow: hidden; overscroll-behavior: contain; }
        #confirm-title { font-size: 1.15rem; margin: 0; }
        .auth-box { max-width: 28rem; margin: 3rem auto; }
        .auth-box h2 { margin-bottom: var(--pico-spacing); }
        /* the logout button in the menu looks like the other menu links */
        nav form.logout { margin: 0; }
        nav form.logout button { all: unset; cursor: pointer; color: var(--pico-primary); padding: var(--pico-nav-link-spacing-vertical) var(--pico-nav-link-spacing-horizontal); margin: calc(var(--pico-nav-link-spacing-vertical) * -1) calc(var(--pico-nav-link-spacing-horizontal) * -1); border-radius: var(--pico-border-radius); }
        nav form.logout button:hover { text-decoration: underline; }
        nav form.logout button:focus-visible { outline: 2px solid var(--pico-primary-focus); outline-offset: 2px; }
    </style>
</head>
<body>
<header class="container">
    <nav>
        <ul><li><strong>YNAB Import</strong></li></ul>
        <?php if (service('auth')->user() !== null): ?>
        <ul>
            <li><a href="<?= site_url('splitwise') ?>">Splitwise</a></li>
            <li><a href="<?= site_url('banks') ?>">Banche</a></li>
            <li><a href="<?= site_url('import') ?>">Importa</a></li>
            <li><a href="<?= site_url('profiles') ?>">Profili</a></li>
            <li><a href="<?= site_url('runs') ?>">Storico</a></li>
            <li><a href="<?= site_url('account') ?>">Account</a></li>
            <li>
                <form method="post" action="<?= site_url('logout') ?>" class="logout">
                    <?= csrf_field() ?>
                    <button type="submit">Esci</button>
                </form>
            </li>
        </ul>
        <?php endif ?>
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

<dialog id="confirm-dialog" aria-labelledby="confirm-title" closedby="any">
    <article>
        <h1 id="confirm-title"></h1>
        <footer>
            <form method="dialog">
                <button value="cancel" class="secondary" autofocus>Annulla</button>
                <button value="ok">Conferma</button>
            </form>
        </footer>
    </article>
</dialog>

<script>
// POST forms: <form data-confirm="Question?"> asks in a dialog before sending, and a form
// already sent is not sent again (double click, Enter pressed twice) while the next page loads.
(() => {
    const dialog = document.getElementById('confirm-dialog');
    const title = document.getElementById('confirm-title');
    const confirmed = new WeakSet();
    const submitButtons = form => [...form.elements].filter(el => el.type === 'submit');

    document.addEventListener('submit', e => {
        const form = e.target;
        if (e.defaultPrevented || form.method !== 'post') return;

        if (form.dataset.confirm && !confirmed.has(form)) {
            e.preventDefault();
            const submitter = e.submitter;
            title.textContent = form.dataset.confirm;
            dialog.returnValue = '';
            dialog.addEventListener('close', () => {
                const ok = dialog.returnValue === 'ok';
                dialog.returnValue = '';
                if (ok) {
                    confirmed.add(form);
                    form.requestSubmit(submitter);
                }
            }, { once: true });
            dialog.showModal();
            return;
        }
        confirmed.delete(form);

        if (form.dataset.submitting) {
            e.preventDefault();
            return;
        }
        form.dataset.submitting = '1';
        e.submitter?.setAttribute('aria-busy', 'true');
        // after the browser has read the clicked button's name and value
        setTimeout(() => submitButtons(form).filter(b => !b.disabled).forEach(b => {
            b.disabled = true;
            b.dataset.sending = '1';
        }));
    });

    // back from the next page: the restored page must be usable again
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        document.querySelectorAll('form[data-submitting]').forEach(form => {
            delete form.dataset.submitting;
            submitButtons(form).filter(b => b.dataset.sending).forEach(b => {
                b.disabled = false;
                delete b.dataset.sending;
            });
            form.querySelector('[aria-busy]')?.removeAttribute('aria-busy');
        });
    });
})();
</script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
