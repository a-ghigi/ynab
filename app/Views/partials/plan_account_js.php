<script>
// Fills one or more account <select>s with the accounts of the selected plan.
async function loadAccounts(planSelect, ...accountSelects) {
    accountSelects = accountSelects.filter(Boolean);
    for (const s of accountSelects) s.innerHTML = '<option value="">—</option>';
    if (!planSelect.value) return;
    accountSelects.forEach(s => s.setAttribute('aria-busy', 'true'));
    try {
        const res = await fetch(<?= json_encode(site_url('api/plans')) ?> + '/' + encodeURIComponent(planSelect.value) + '/accounts');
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
</script>
