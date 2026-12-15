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

// The error goes in the element with id "<plan select id>-error" (role="status"), under the plan.
async function fillAccounts(fresh, planSelect, accountSelects) {
    accountSelects = accountSelects.filter(Boolean);
    const status = document.getElementById(planSelect.id + '-error');
    if (status) status.textContent = '';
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
        const message = 'Errore nel caricamento degli account YNAB: ' + e.message;
        if (status) status.textContent = message; else console.error(message);
    } finally {
        accountSelects.forEach(s => s.removeAttribute('aria-busy'));
    }
}

// <button type="button" data-refresh-accounts data-plan="plan" data-accounts="account,holding">:
// reloads those selects from YNAB.
document.addEventListener('click', async e => {
    const button = e.target.closest('[data-refresh-accounts]');
    if (!button || button.getAttribute('aria-busy') === 'true') return;
    const plan = document.getElementById(button.dataset.plan);
    if (!plan.value) {
        plan.focus();
        return;
    }
    button.setAttribute('aria-busy', 'true');
    try {
        await refreshAccounts(plan, ...button.dataset.accounts.split(',').map(id => document.getElementById(id)));
    } finally {
        button.removeAttribute('aria-busy');
    }
});
</script>
