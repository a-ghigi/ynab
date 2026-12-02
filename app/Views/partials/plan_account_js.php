<script>
// Fills one or more account <select>s with the accounts of the selected plan.
function loadAccounts(planSelect, ...accountSelects) {
    return fillAccounts(false, planSelect, accountSelects);
}

// Same, re-reading the accounts from YNAB instead of the cache; keeps the current choices.
function refreshAccounts(planSelect, ...accountSelects) {
    accountSelects = accountSelects.filter(Boolean);
    for (const s of accountSelects) if (s.value) s.dataset.selected = s.value;
    return fillAccounts(true, planSelect, accountSelects);
}

async function fillAccounts(fresh, planSelect, accountSelects) {
    accountSelects = accountSelects.filter(Boolean);
    for (const s of accountSelects) s.innerHTML = '<option value="">—</option>';
    if (!planSelect.value) return;
    accountSelects.forEach(s => s.setAttribute('aria-busy', 'true'));
    try {
        const res = await fetch(<?= json_encode(site_url('api/plans')) ?> + '/' + encodeURIComponent(planSelect.value) + '/accounts' + (fresh ? '?refresh=1' : ''));
        const body = await res.json();
        if (!res.ok) throw new Error(body.messages ? Object.values(body.messages).join(' ') : res.statusText);
        for (const s of accountSelects) {
            for (const a of body.accounts) s.add(new Option(a.name + (a.closed ? ' (chiuso)' : ''), a.id));
            if (s.dataset.selected) s.value = s.dataset.selected;
        }
    } catch (e) {
        alert('Errore nel caricamento degli account YNAB: ' + e.message);
    } finally {
        accountSelects.forEach(s => s.removeAttribute('aria-busy'));
    }
}

// <a data-refresh-accounts data-plan="plan" data-accounts="account,holding">: reloads those selects from YNAB.
document.addEventListener('click', e => {
    const link = e.target.closest('[data-refresh-accounts]');
    if (!link) return;
    e.preventDefault();
    const plan = document.getElementById(link.dataset.plan);
    if (!plan.value) return;
    refreshAccounts(plan, ...link.dataset.accounts.split(',').map(id => document.getElementById(id)));
});
</script>
