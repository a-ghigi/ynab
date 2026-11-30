<script>
async function loadAccounts(planSelect, accountSelect) {
    accountSelect.innerHTML = '<option value="">—</option>';
    if (!planSelect.value) return;
    accountSelect.setAttribute('aria-busy', 'true');
    try {
        const res = await fetch(<?= json_encode(site_url('api/plans')) ?> + '/' + encodeURIComponent(planSelect.value) + '/accounts');
        const body = await res.json();
        if (!res.ok) throw new Error(body.messages ? Object.values(body.messages).join(' ') : res.statusText);
        for (const a of body.accounts) {
            const o = new Option(a.name + (a.closed ? ' (chiuso)' : ''), a.id);
            accountSelect.add(o);
        }
        if (accountSelect.dataset.selected) accountSelect.value = accountSelect.dataset.selected;
    } catch (e) {
        alert('Errore nel caricamento degli account YNAB: ' + e.message);
    } finally {
        accountSelect.removeAttribute('aria-busy');
    }
}
</script>
