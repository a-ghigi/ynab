<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Importa estratto conto</h2>

<?php if ($ynabError): ?>
    <p class="flash-error"><?= esc($ynabError) ?></p>
<?php endif ?>

<?php if ($profiles === []): ?>
    <p>Nessun profilo di import configurato. <a href="<?= site_url('profiles/new') ?>">Crea il primo profilo</a> per descrivere il formato del file della tua banca.</p>
<?php else: ?>
<form method="post" action="<?= site_url('import/analyze') ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <label>Profilo file
        <select name="profile_id" id="profile" required>
            <?php foreach ($profiles as $p): ?>
                <option value="<?= $p['id'] ?>"
                        data-plan="<?= esc($p['default_plan_id'] ?? '', 'attr') ?>"
                        data-account="<?= esc($p['default_account_id'] ?? '', 'attr') ?>"
                        data-holding="<?= esc($p['default_holding_account_id'] ?? '', 'attr') ?>"
                        <?= set_select('profile_id', (string) $p['id']) ?>><?= esc($p['name']) ?></option>
            <?php endforeach ?>
        </select>
    </label>

    <div class="grid">
        <label>Plan (budget) YNAB
            <select name="plan_id" id="plan" required>
                <option value="">—</option>
                <?php foreach ($plans as $plan): ?>
                    <option value="<?= esc($plan['id'], 'attr') ?>" <?= set_select('plan_id', $plan['id']) ?>><?= esc($plan['name']) ?></option>
                <?php endforeach ?>
            </select>
            <a href="#" data-refresh-accounts data-plan="plan" data-accounts="account,holding"><small>↻ Aggiorna conti da YNAB</small></a>
        </label>
        <label>Account YNAB
            <select name="account_id" id="account" required data-selected="<?= esc(old('account_id') ?? '', 'attr') ?>">
                <option value="">—</option>
            </select>
        </label>
    </div>

    <label>Account di appoggio <small class="muted">(facoltativo, es. Splitwise)</small>
        <select name="holding_account_id" id="holding" data-selected="<?= esc(old('holding_account_id') ?? '', 'attr') ?>">
            <option value="">—</option>
        </select>
        <small>I movimenti con flag rosso in questo account che corrispondono a righe del file vengono proposti per lo spostamento sull'account YNAB scelto sopra, invece di crearne di nuovi.</small>
    </label>

    <div class="grid">
        <label>File (CSV o XLSX)
            <input type="file" name="file" accept=".csv,.txt,.xlsx" required>
        </label>
        <label>Tolleranza date (± giorni)
            <input type="number" name="tolerance" min="0" max="30" value="<?= esc(old('tolerance') ?? $tolerance, 'attr') ?>" required>
        </label>
    </div>

    <button type="submit">Analizza</button>
</form>
<?php endif ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?= view('partials/plan_account_js') ?>
<script>
(() => {
    const profile = document.getElementById('profile');
    const plan = document.getElementById('plan');
    const account = document.getElementById('account');
    const holding = document.getElementById('holding');
    if (!profile) return;

    function applyProfileDefaults() {
        const opt = profile.selectedOptions[0];
        if (opt && opt.dataset.plan) {
            plan.value = opt.dataset.plan;
            account.dataset.selected = opt.dataset.account || '';
            holding.dataset.selected = opt.dataset.holding || '';
        }
        loadAccounts(plan, account, holding);
    }
    profile.addEventListener('change', applyProfileDefaults);
    plan.addEventListener('change', () => {
        account.dataset.selected = holding.dataset.selected = '';
        loadAccounts(plan, account, holding);
    });

    if (plan.value) { loadAccounts(plan, account, holding); } else { applyProfileDefaults(); }
})();
</script>
<?= $this->endSection() ?>
