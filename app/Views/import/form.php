<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Importa movimenti</h2>

<?php if ($ynabError): ?>
    <p class="flash-error"><?= esc($ynabError) ?></p>
<?php endif ?>

<?php if ($profiles === [] && $bankAccounts === []): ?>
    <p>Nessun profilo di import configurato. <a href="<?= site_url('profiles/new') ?>">Crea il primo profilo</a> per descrivere il formato del file della tua banca, oppure <a href="<?= site_url('banks') ?>">collega un conto</a> per leggere i movimenti direttamente dalla banca.</p>
<?php else: ?>
<form method="post" action="<?= site_url('import/analyze') ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <?php if ($profiles !== [] && $bankAccounts !== []): ?>
    <fieldset>
        <legend>Origine dei movimenti</legend>
        <label><input type="radio" name="source" value="file" <?= $source === 'file' ? 'checked' : '' ?>> File (CSV o XLSX)</label>
        <label><input type="radio" name="source" value="bank" <?= $source === 'bank' ? 'checked' : '' ?>> Conto bancario (Enable Banking)</label>
    </fieldset>
    <?php else: ?>
        <input type="hidden" name="source" value="<?= $bankAccounts !== [] && $profiles === [] ? 'bank' : 'file' ?>">
    <?php endif ?>

    <?php if ($profiles !== []): ?>
    <div data-source="file">
        <label>Profilo file
            <select name="profile_id" id="profile" required>
                <?php foreach ($profiles as $p): ?>
                    <option value="<?= $p['id'] ?>"
                            data-plan="<?= esc($p['default_plan_id'] ?? '', 'attr') ?>"
                            data-account="<?= esc($p['default_account_id'] ?? '', 'attr') ?>"
                            data-holding="<?= esc($p['default_holding_account_id'] ?? '', 'attr') ?>"
                            data-flag-red="<?= empty($p['default_flag_red']) ? '0' : '1' ?>"
                            <?= (string) $p['id'] === $profileId ? 'selected' : '' ?>><?= esc($p['name']) ?></option>
                <?php endforeach ?>
            </select>
        </label>
    </div>
    <?php endif ?>

    <?php if ($bankAccounts !== []): ?>
    <div data-source="bank">
        <label for="bank-account">Conto bancario</label>
        <select name="bank_account_id" id="bank-account" required>
            <?php foreach ($bankAccounts as $a): ?>
                <?php $expired = $a['valid_until'] && strtotime($a['valid_until']) < time() ?>
                <option value="<?= $a['id'] ?>"
                        data-plan="<?= esc($a['default_plan_id'] ?? '', 'attr') ?>"
                        data-account="<?= esc($a['default_account_id'] ?? '', 'attr') ?>"
                        data-holding="<?= esc($a['default_holding_account_id'] ?? '', 'attr') ?>"
                        data-flag-red="<?= empty($a['default_flag_red']) ? '0' : '1' ?>"
                        data-date-from="<?= esc($a['date_from'], 'attr') ?>"
                        <?= (string) $a['id'] === $bankAccount ? 'selected' : '' ?>
                        <?= $expired ? 'disabled' : '' ?>><?= esc(\App\Models\BankAccountModel::label($a)) ?><?= $expired ? ' (consenso scaduto)' : '' ?></option>
            <?php endforeach ?>
        </select>
        <small><a href="<?= site_url('banks') ?>">Gestisci i conti collegati</a></small>
        <div class="grid">
            <label>Dal
                <input type="date" name="date_from" id="date-from" value="<?= esc($dateFrom, 'attr') ?>" required aria-describedby="date-from-help">
            </label>
            <label>Al <small class="muted">(facoltativo)</small>
                <input type="date" name="date_to" value="<?= esc($dateTo, 'attr') ?>">
            </label>
        </div>
        <small class="muted" id="date-from-help">La banca concede di norma gli ultimi 90 giorni (per le carte la data proposta è più vicina: alcune banche ne concedono meno). Sono importati solo i movimenti contabilizzati.</small>
    </div>
    <?php endif ?>

    <div class="grid">
        <div>
            <label for="plan">Plan (budget) YNAB</label>
            <select name="plan_id" id="plan" required aria-describedby="plan-error">
                <option value="">—</option>
                <?php foreach ($plans as $plan): ?>
                    <option value="<?= esc($plan['id'], 'attr') ?>" <?= set_select('plan_id', $plan['id']) ?>><?= esc($plan['name']) ?></option>
                <?php endforeach ?>
            </select>
            <button type="button" class="link" data-refresh-accounts data-plan="plan" data-accounts="account,holding">↻ Aggiorna conti da YNAB</button>
            <small id="plan-error" class="field-error" role="status"></small>
        </div>
        <div>
            <label for="account">Account YNAB</label>
            <select name="account_id" id="account" required data-selected="<?= esc(old('account_id') ?? '', 'attr') ?>">
                <option value="">—</option>
            </select>
        </div>
    </div>

    <label for="holding">Account di appoggio <small class="muted">(facoltativo, es. Splitwise)</small></label>
    <select name="holding_account_id" id="holding" aria-describedby="holding-help" data-selected="<?= esc(old('holding_account_id') ?? '', 'attr') ?>">
        <option value="">—</option>
    </select>
    <small id="holding-help">I movimenti con flag rosso in questo account che corrispondono a righe importate vengono proposti per lo spostamento sull'account YNAB scelto sopra, invece di crearne di nuovi.</small>

    <label>
        <input type="checkbox" name="flag_red" value="1" id="flag-red" aria-describedby="flag-red-help" <?= old('flag_red') === '1' ? 'checked' : '' ?>>
        Flag rosso sui movimenti creati
    </label>
    <small class="checkbox-help" id="flag-red-help">Così un import successivo, con questo account come account di appoggio, può spostarli. Esempio: PayPal importato in "Da assegnare", poi spostato sulla carta dall'import della carta di credito.</small>

    <div class="grid">
        <?php if ($profiles !== []): ?>
        <label data-source="file">File (CSV o XLSX)
            <input type="file" name="file" accept=".csv,.txt,.xlsx" required>
        </label>
        <?php endif ?>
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
    const plan = document.getElementById('plan');
    const account = document.getElementById('account');
    const holding = document.getElementById('holding');
    if (!plan) return;
    const selects = { file: document.getElementById('profile'), bank: document.getElementById('bank-account') };

    function source() {
        const checked = document.querySelector('input[name="source"]:checked');
        return checked ? checked.value : document.querySelector('input[name="source"]').value;
    }

    // shows the inputs of the chosen source; the hidden ones are disabled, so they are neither required nor sent
    function applySource() {
        const current = source();
        document.querySelectorAll('[data-source]').forEach(el => {
            const on = el.dataset.source === current;
            el.hidden = !on;
            el.querySelectorAll('input, select').forEach(i => { i.disabled = !on; });
        });
    }

    // plan/accounts preselected by the chosen profile or bank account
    function applyDefaults() {
        const select = selects[source()];
        const opt = select && select.selectedOptions[0];
        if (opt && opt.dataset.flagRed !== undefined) {
            document.getElementById('flag-red').checked = opt.dataset.flagRed === '1';
        }
        if (opt && opt.dataset.plan) {
            plan.value = opt.dataset.plan;
            account.dataset.selected = opt.dataset.account || '';
            holding.dataset.selected = opt.dataset.holding || '';
        }
        loadAccounts(plan, account, holding);
    }

    document.querySelectorAll('input[name="source"]').forEach(r => r.addEventListener('change', () => { applySource(); applyDefaults(); }));
    Object.values(selects).forEach(s => s && s.addEventListener('change', applyDefaults));
    // start date proposed for the chosen bank account (cards allow a shorter history)
    const bankAccount = selects.bank;
    const dateFrom = document.getElementById('date-from');
    if (bankAccount && dateFrom) {
        bankAccount.addEventListener('change', () => {
            const opt = bankAccount.selectedOptions[0];
            if (opt && opt.dataset.dateFrom) dateFrom.value = opt.dataset.dateFrom;
        });
    }
    plan.addEventListener('change', () => {
        account.dataset.selected = holding.dataset.selected = '';
        loadAccounts(plan, account, holding);
    });

    applySource();
    if (plan.value) { loadAccounts(plan, account, holding); } else { applyDefaults(); }
})();
</script>
<?= $this->endSection() ?>
