<?php
$old      = static fn (string $field) => old($field) ?? ($settings[$field] ?? '');
$selected = array_map('intval', (array) (old('group_ids') ?? $settings['group_ids']));
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2>Impostazioni Splitwise</h2>

<?php foreach ($apiErrors as $e): ?>
    <p class="flash-error"><?= esc($e) ?></p>
<?php endforeach ?>

<form method="post" action="<?= site_url('splitwise/settings') ?>">
    <?= csrf_field() ?>
    <label for="plan">Plan (budget) YNAB</label>
    <select name="plan_id" id="plan" required aria-describedby="plan-error">
        <option value="">—</option>
        <?php foreach ($plans as $plan): ?>
            <option value="<?= esc($plan['id'], 'attr') ?>" <?= $old('plan_id') === $plan['id'] ? 'selected' : '' ?>><?= esc($plan['name']) ?></option>
        <?php endforeach ?>
    </select>
    <button type="button" class="link" data-refresh-accounts data-plan="plan" data-accounts="src,sw">↻ Aggiorna conti da YNAB</button>
    <small id="plan-error" class="field-error" role="status"></small>
    <div class="grid">
        <label>Conto sorgente <small class="muted">(da cui pago)</small>
            <select name="src_account_id" id="src" required data-selected="<?= esc($old('src_account_id'), 'attr') ?>">
                <option value="">—</option>
            </select>
        </label>
        <label>Conto Splitwise <small class="muted">(crediti e debiti verso gli altri)</small>
            <select name="sw_account_id" id="sw" required data-selected="<?= esc($old('sw_account_id'), 'attr') ?>">
                <option value="">—</option>
            </select>
        </label>
    </div>

    <fieldset>
        <legend>Gruppi da importare</legend>
        <?php if ($groups === []): ?>
            <p class="muted">Nessun gruppo letto da Splitwise.</p>
        <?php endif ?>
        <?php foreach ($groups as $g): ?>
            <label>
                <input type="checkbox" name="group_ids[]" value="<?= $g['id'] ?>" <?= in_array($g['id'], $selected, true) ? 'checked' : '' ?>>
                <?= esc($g['name']) ?>
                <span class="muted">· <?= esc(implode(', ', array_column($g['members'], 'first_name'))) ?></span>
            </label>
        <?php endforeach ?>
    </fieldset>

    <button type="submit">Salva</button>
</form>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?= view('partials/plan_account_js') ?>
<script>
(() => {
    const plan = document.getElementById('plan');
    const src = document.getElementById('src');
    const sw = document.getElementById('sw');
    plan.addEventListener('change', () => {
        src.dataset.selected = sw.dataset.selected = '';
        loadAccounts(plan, src, sw);
    });
    if (plan.value) loadAccounts(plan, src, sw);
})();
</script>
<?= $this->endSection() ?>
