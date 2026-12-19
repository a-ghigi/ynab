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
        /* Y-arrow palette (favicon): navy #1b365d, blue #2c53d6, green #05b084, mint #d0f8e5.
           Same selectors as Pico's themes, so these win by coming later. */
        :root:not([data-theme=dark]), [data-theme=light] {
            --brand-navy: #1b365d;
            --pico-primary: #2c53d6;
            --pico-primary-background: #2c53d6;
            --pico-primary-underline: rgba(44, 83, 214, .5);
            --pico-primary-hover: #1b365d;
            --pico-primary-hover-background: #1b365d;
            --pico-primary-focus: rgba(44, 83, 214, .4);
            --pico-primary-inverse: #fff;
            --pico-h1-color: #1b365d; --pico-h2-color: #1b365d; --pico-h3-color: #1b365d;
            --pico-h4-color: #1b365d; --pico-h5-color: #1b365d; --pico-h6-color: #1b365d;
            --amount-pos: #087f5b;                   /* green darkened: #05b084 is too light for text on white */
            --ok-border: #05b084; --ok-background: #d0f8e5; --ok-color: #1b365d;
            --err-border: #c62828; --err-background: #f8d0d3; --err-color: #1b365d;   /* mint's lightness and saturation, red hue */
        }
        @media only screen and (prefers-color-scheme: dark) {
            :root:not([data-theme]) {
                /* navy would vanish on the dark background: Pico's own dark heading colours */
                --pico-h1-color: #f0f1f3; --pico-h2-color: #e0e3e7; --pico-h3-color: #c2c7d0;
                --pico-h4-color: #b3b9c5; --pico-h5-color: #a4acba; --pico-h6-color: #8891a4;
                --brand-navy: #f0f1f3;
                --pico-primary: #5b8def;
                --pico-primary-background: #2c53d6;
                --pico-primary-underline: rgba(91, 141, 239, .5);
                --pico-primary-hover: #8fb0f5;
                --pico-primary-hover-background: #3d63e0;
                --pico-primary-focus: rgba(91, 141, 239, .45);
                --pico-primary-inverse: #fff;
                --amount-pos: #05b084;
                --ok-border: #05b084; --ok-background: rgba(5, 176, 132, .14); --ok-color: #d0f8e5;
                --err-border: #e5484d; --err-background: rgba(198, 40, 40, .2); --err-color: #f8d0d3;
            }
        }
        [data-theme=dark] {
            --pico-h1-color: #f0f1f3; --pico-h2-color: #e0e3e7; --pico-h3-color: #c2c7d0;
            --pico-h4-color: #b3b9c5; --pico-h5-color: #a4acba; --pico-h6-color: #8891a4;
            --brand-navy: #f0f1f3;
            --pico-primary: #5b8def;
            --pico-primary-background: #2c53d6;
            --pico-primary-underline: rgba(91, 141, 239, .5);
            --pico-primary-hover: #8fb0f5;
            --pico-primary-hover-background: #3d63e0;
            --pico-primary-focus: rgba(91, 141, 239, .45);
            --pico-primary-inverse: #fff;
            --amount-pos: #05b084;
            --ok-border: #05b084; --ok-background: rgba(5, 176, 132, .14); --ok-color: #d0f8e5;
            --err-border: #e5484d; --err-background: rgba(198, 40, 40, .2); --err-color: #f8d0d3;
        }
        .brand { display: inline-flex; align-items: center; gap: .5rem; color: var(--brand-navy); }
        table { font-size: .9em; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        td.date { white-space: nowrap; }
        /* EUR amount typed for a movement in another currency, under its amount */
        td.num input.eur-amount { display: block; width: 7.5em; margin: .3em 0 0 auto; padding: .25em .5em; height: auto; text-align: right; font-size: inherit; }
        .neg { color: #c62828; } .pos { color: var(--amount-pos); }
        .muted { color: var(--pico-muted-color); font-size: .85em; }
        /* help text under a checkbox: Pico styles it only after text inputs; indented to the label text (box 1.25em + gap .5em + the space before the text) */
        .checkbox-help { display: block; margin: calc(var(--pico-spacing) * -.5) 0 var(--pico-spacing); padding-inline-start: 2rem; color: var(--pico-muted-color); }
        .badge { display:inline-block; padding:.1em .5em; border-radius:.4em; font-size:.8em; background: var(--pico-secondary-background); color: var(--pico-secondary-inverse); }
        .flash-error { border-left: 4px solid var(--err-border); background: var(--err-background); color: var(--err-color); padding: .6em 1em; border-radius: var(--pico-border-radius); }
        ul.flash-error { padding-inline-start: 2.25em; }
        ul.flash-error li { list-style: disc; }
        .flash-ok { border-left: 4px solid var(--ok-border); background: var(--ok-background); color: var(--ok-color); padding: .6em 1em; border-radius: var(--pico-border-radius); }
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
        /* "Solo su YNAB": reconciled rows hidden until the toggle shows them */
        .hide-reconciled tr.reconciled { display: none; }
        .only-reconciled { display: none; }
        .hide-reconciled .only-reconciled { display: block; }
        .hide-reconciled:has(.only-reconciled) .table-wrap { display: none; }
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
        /* while sending: no Pico spinner, it would widen the button and push the other links left */
        nav form.logout button[aria-busy=true] { cursor: progress; opacity: .6; }
        nav form.logout button[aria-busy=true]::before { display: none; }
        /* Menu: inline when the links fit in the row (.is-wide, set by the script at the bottom),
           otherwise a popover opened by the ⋮ button. Without script it stays a popover. */
        .site-header nav > * { flex-shrink: 0; }
        .site-header nav li { white-space: nowrap; }
        .site-header.is-measuring * { transition: none !important; }
        .menu-button { all: unset; box-sizing: border-box; display: inline-grid; place-items: center; inline-size: 2.75rem; block-size: 2.75rem;
            border-radius: var(--pico-border-radius); color: var(--pico-primary); cursor: pointer; anchor-name: --menu-button; }
        .menu-button:hover { background: var(--pico-secondary-background); color: var(--pico-primary-inverse); }
        .menu-button:focus-visible { outline: 2px solid var(--pico-primary-focus); outline-offset: 2px; }
        .site-header.is-wide .menu-button { display: none; }
        /* Pico's "nav ul { display: flex }" would beat the browser's hiding of a closed popover */
        .site-menu[popover]:not(:is(:popover-open, .\:popover-open)) { display: none; }
        .site-menu[popover] {
            position: fixed; inset: auto;
            inset-block-start: 4.5rem;                          /* without anchor positioning: about the header height */
            inset-block-start: anchor(--menu-button bottom);
            inset-inline-end: 1rem;
            inline-size: min(80dvw, 16rem); max-block-size: calc(100dvh - 6rem); overflow: auto;
            margin: .25rem 0 0; padding: .4rem 0;
            border: 1px solid var(--pico-muted-border-color); border-radius: var(--pico-border-radius);
            background: var(--pico-background-color); color: var(--pico-color); box-shadow: var(--pico-card-box-shadow);
        }
        .site-menu[popover]:is(:popover-open, .\:popover-open) { display: flex; flex-direction: column; align-items: stretch; }
        .site-menu[popover] li { padding: 0; }
        .site-menu[popover] a, .site-menu[popover] form.logout button { display: block; margin: 0; padding: .65rem 1.1rem; border-radius: 0; }
        .site-menu[popover] a:hover, .site-menu[popover] form.logout button:hover { background: var(--pico-secondary-background); color: var(--pico-primary-inverse); text-decoration: none; }
        /* current page: underline, not colour alone */
        .site-menu a[aria-current=page] { text-decoration: underline; text-decoration-thickness: 2px; text-underline-offset: .35em; }
        .site-menu[popover] a[aria-current=page] { font-weight: 600; }
    </style>
</head>
<body>
<header class="container site-header">
    <nav aria-label="Principale">
        <ul><li><strong class="brand"><img src="<?= base_url('favicon.svg') ?>" alt="" width="24" height="24">YNAB Import</strong></li></ul>
        <?php if (service('auth')->user() !== null): ?>
        <?php $section = explode('/', uri_string())[0] ?>
        <button type="button" class="menu-button" popovertarget="site-menu" aria-controls="site-menu" aria-label="Menu">
            <svg aria-hidden="true" width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>
        </button>
        <ul id="site-menu" class="site-menu" popover="auto">
            <?php foreach (['splitwise' => 'Splitwise', 'banks' => 'Banche', 'import' => 'Importa', 'profiles' => 'Profili', 'runs' => 'Storico', 'account' => 'Account'] as $path => $label): ?>
                <li><a href="<?= site_url($path) ?>"<?= $section === $path ? ' aria-current="page"' : '' ?>><?= $label ?></a></li>
            <?php endforeach ?>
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
// Menu: inline if the links fit in the header row, otherwise the popover behind the ⋮ button.
// Measured, not a fixed breakpoint, so more links or larger text move the switch point.
(() => {
    const header = document.querySelector('.site-header');
    const nav = header?.querySelector('nav');
    const menu = document.getElementById('site-menu');
    if (!menu) return;
    if (!Object.hasOwn(HTMLElement.prototype, 'popover')) {
        // browsers without popovers: always inline, wrapping onto more lines if needed
        menu.removeAttribute('popover');
        header.classList.add('is-wide');
        nav.style.flexWrap = 'wrap';
        return;
    }
    let lastWidth = 0;
    const update = () => {
        const width = nav.clientWidth;
        const wide = header.classList.contains('is-wide');
        // collapsed: measure again only when there is more room, so the layout does not thrash
        if (!wide && width <= lastWidth) { lastWidth = width; return; }
        lastWidth = width;
        const wasOpen = menu.matches(':popover-open');
        header.classList.add('is-measuring', 'is-wide');
        menu.removeAttribute('popover');
        // Pico pulls the last list out by a negative margin: that much overflow still fits
        // (+1: scrollWidth is rounded to whole pixels)
        const slack = Math.max(0, -parseFloat(getComputedStyle(menu).marginInlineEnd) || 0) + 1;
        if (nav.scrollWidth - slack > nav.clientWidth) {
            header.classList.remove('is-wide');
            menu.setAttribute('popover', 'auto');
            if (wasOpen) menu.showPopover();
        }
        requestAnimationFrame(() => header.classList.remove('is-measuring'));
    };
    new ResizeObserver(update).observe(nav);
    update();
})();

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
