<?php
/** @var array $profile */
$isNew = empty($profile['id']);
$v = static fn (string $f) => old($f) ?? ($profile[$f] ?? '');
$sel = static fn (string $f, string $val) => (string) $v($f) === $val ? 'selected' : '';
$chk = static fn (string $f) => (old($f) !== null ? (bool) old($f) : ! empty($profile[$f])) ? 'checked' : '';
?>
<?= $this->extend('layout') ?>
<?= $this->section('content') ?>
<h2><?= $isNew ? 'Nuovo profilo' : 'Profilo: ' . esc($profile['name']) ?></h2>

<form method="post" action="<?= site_url($isNew ? 'profiles' : 'profiles/' . $profile['id']) ?>">
    <?= csrf_field() ?>
    <label>Nome <input name="name" value="<?= esc($v('name'), 'attr') ?>" required maxlength="100" autocomplete="off" placeholder="es. Banca X conto corrente"></label>

    <fieldset>
        <legend><strong>File</strong></legend>
        <div class="grid">
            <label>Tipo
                <select name="file_type">
                    <option value="auto" <?= $sel('file_type', 'auto') ?>>Automatico (da estensione)</option>
                    <option value="csv" <?= $sel('file_type', 'csv') ?>>CSV</option>
                    <option value="xlsx" <?= $sel('file_type', 'xlsx') ?>>XLSX</option>
                </select>
            </label>
            <label>Separatore CSV
                <select name="delimiter">
                    <?php foreach (['auto' => 'Automatico', 'semicolon' => 'Punto e virgola ;', 'comma' => 'Virgola ,', 'tab' => 'Tab', 'pipe' => 'Pipe |'] as $k => $l): ?>
                        <option value="<?= $k ?>" <?= $sel('delimiter', $k) ?>><?= $l ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <label>Codifica CSV
                <select name="encoding">
                    <?php foreach (['UTF-8', 'Windows-1252', 'ISO-8859-1'] as $e): ?>
                        <option <?= $sel('encoding', $e) ?>><?= $e ?></option>
                    <?php endforeach ?>
                </select>
            </label>
        </div>
        <div class="grid">
            <label>Righe da saltare all'inizio
                <input type="number" name="skip_rows" min="0" max="999" value="<?= esc((string) $v('skip_rows'), 'attr') ?>">
            </label>
            <label>Delimitatore di testo CSV
                <input name="enclosure" maxlength="1" value="<?= esc($v('enclosure'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
            </label>
            <label class="grid-check"><input type="checkbox" name="has_header" value="1" <?= $chk('has_header') ?>> La prima riga (dopo quelle saltate) è l'intestazione</label>
        </div>
    </fieldset>

    <fieldset>
        <legend><strong>Colonne</strong></legend>
        <p class="muted">
            Per ogni campo indica la colonna del file: col <strong>nome dell'intestazione</strong> (consigliato, es. <code>Data contabile</code>),
            con la <strong>lettera</strong> come in Excel (<code>B</code>) o col <strong>numero</strong> (<code>2</code>).
            Lettere e numeri contano dalla colonna A del foglio, anche se è vuota.
            Usando i nomi, la riga d'intestazione viene trovata da sola anche se sopra ci sono titoli o righe vuote.
        </p>
        <div class="grid">
            <div>
                <label for="col-date">Colonna data</label>
                <input name="col_date" id="col-date" value="<?= esc($v('col_date'), 'attr') ?>" required autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="col-date-help">
                <small id="col-date-help">Data con cui il movimento viene inserito su YNAB</small>
            </div>
            <div>
                <label for="col-check-date">Colonna data per il controllo <small class="muted">(facoltativa)</small></label>
                <input name="col_check_date" id="col-check-date" value="<?= esc((string) $v('col_check_date'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="col-check-date-help">
                <small id="col-check-date-help">Es. <code>Data Op.</code> se sopra c'è la data valuta: definisce il periodo dell'estratto (per “solo su YNAB”) e vale come data alternativa nel confronto</small>
            </div>
            <div>
                <label for="date-format">Formato data</label>
                <input name="date_format" id="date-format" value="<?= esc($v('date_format'), 'attr') ?>" required list="date-formats" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="date-format-help">
                <small id="date-format-help">Formato PHP; nei file XLSX le date vere vengono riconosciute da sole.</small>
                <datalist id="date-formats"><option>d/m/Y</option><option>d/m/y</option><option>d-m-Y</option><option>d.m.Y</option><option>Y-m-d</option><option>m/d/Y</option></datalist>
            </div>
        </div>
        <div class="grid">
            <div>
                <label for="col-payee">Colonna beneficiario <small class="muted">(facoltativa)</small></label>
                <input name="col_payee" id="col-payee" value="<?= esc((string) $v('col_payee'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
            </div>
            <div>
                <label for="col-memo">Colonne note / descrizione <small class="muted">(facoltative)</small></label>
                <input name="col_memo" id="col-memo" value="<?= esc((string) $v('col_memo'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="col-memo-help">
                <small id="col-memo-help">Più colonne separate da virgola</small>
            </div>
        </div>
    </fieldset>

    <fieldset>
        <legend><strong>Importi</strong></legend>
        <label><input type="radio" name="amount_mode" value="single" <?= $v('amount_mode') === 'single' ? 'checked' : '' ?>> Una colonna con segno (negativo = uscita)</label>
        <label><input type="radio" name="amount_mode" value="debit_credit" <?= $v('amount_mode') === 'debit_credit' ? 'checked' : '' ?>> Due colonne Dare (uscite) / Avere (entrate)</label>
        <div class="grid">
            <label data-amount-mode="single">Colonna importo <input name="col_amount" value="<?= esc((string) $v('col_amount'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false"></label>
            <label data-amount-mode="debit_credit">Colonna dare / uscite <input name="col_debit" value="<?= esc((string) $v('col_debit'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false"></label>
            <label data-amount-mode="debit_credit">Colonna avere / entrate <input name="col_credit" value="<?= esc((string) $v('col_credit'), 'attr') ?>" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false"></label>
        </div>
        <div class="grid">
            <label>Separatore decimale
                <select name="decimal_sep"><option value="," <?= $sel('decimal_sep', ',') ?>>Virgola ,</option><option value="." <?= $sel('decimal_sep', '.') ?>>Punto .</option></select>
            </label>
            <label>Separatore migliaia
                <select name="thousands_sep">
                    <option value="." <?= $sel('thousands_sep', '.') ?>>Punto .</option>
                    <option value="," <?= $sel('thousands_sep', ',') ?>>Virgola ,</option>
                    <option value=" " <?= $sel('thousands_sep', ' ') ?>>Spazio</option>
                    <option value="'" <?= $sel('thousands_sep', "'") ?>>Apostrofo '</option>
                    <option value="" <?= $sel('thousands_sep', '') ?>>Nessuno</option>
                </select>
            </label>
            <label class="grid-check"><input type="checkbox" name="invert_sign" value="1" <?= $chk('invert_sign') ?>> Inverti segno <span class="muted">(es. carte con spese positive)</span></label>
        </div>
    </fieldset>

    <fieldset>
        <legend><strong>Destinazione YNAB predefinita</strong> <span class="muted">(facoltativa)</span></legend>
        <div class="grid">
            <div>
                <label for="plan">Plan</label>
                <select name="default_plan_id" id="plan" aria-describedby="plan-error">
                    <option value="">—</option>
                    <?php foreach ($plans as $plan): ?>
                        <option value="<?= esc($plan['id'], 'attr') ?>" <?= $sel('default_plan_id', $plan['id']) ?>><?= esc($plan['name']) ?></option>
                    <?php endforeach ?>
                </select>
                <button type="button" class="link" data-refresh-accounts data-plan="plan" data-accounts="account,holding">↻ Aggiorna conti da YNAB</button>
                <small id="plan-error" class="field-error" role="status"></small>
            </div>
            <div>
                <label for="account">Account</label>
                <select name="default_account_id" id="account" data-selected="<?= esc((string) $v('default_account_id'), 'attr') ?>"><option value="">—</option></select>
            </div>
            <div>
                <label for="holding">Account di appoggio <small>(es. Splitwise)</small></label>
                <select name="default_holding_account_id" id="holding" aria-describedby="holding-help" data-selected="<?= esc((string) $v('default_holding_account_id'), 'attr') ?>"><option value="">—</option></select>
                <small id="holding-help">Movimenti con flag rosso da spostare sull'account invece di crearli</small>
            </div>
        </div>
    </fieldset>

    <button type="submit">Salva</button>
</form>

<?php if (! $isNew): ?>
    <hr>
    <h3>Prova il profilo su un file</h3>
    <p class="muted">Salva prima le modifiche, poi carica un file di esempio: viene solo letto, nulla viene inviato a YNAB.</p>
    <form method="post" action="<?= site_url('profiles/' . $profile['id'] . '/test') ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <fieldset role="group">
            <input type="file" name="file" accept=".csv,.txt,.xlsx" required>
            <button type="submit" class="secondary">Prova</button>
        </fieldset>
    </form>

    <?php if ($preview): ?>
        <?php if ($preview->headers): ?>
            <p><strong>Intestazioni trovate:</strong>
            <?php foreach ($preview->headers as $i => $h): ?>
                <code><?= esc(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1)) ?>: <?= esc($h) ?></code>
            <?php endforeach ?></p>
        <?php endif ?>

        <p><strong><?= count($preview->rows) ?></strong> movimenti letti, periodo <?= date_it($preview->periodFrom()) ?> – <?= date_it($preview->periodTo()) ?>.</p>
        <?php if ($preview->warnings): ?>
            <details open><summary><?= count($preview->warnings) ?> righe ignorate</summary>
                <ul class="muted"><?php foreach (array_slice($preview->warnings, 0, 30) as $w): ?><li><?= esc($w) ?></li><?php endforeach ?></ul>
            </details>
        <?php endif ?>

        <h4>Movimenti interpretati (primi 20)</h4>
        <div class="table-wrap"><table class="striped">
            <thead><tr><th>Riga</th><th>Data</th><th>Beneficiario</th><th>Note</th><th class="num">Importo</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($preview->rows, 0, 20) as $r): ?>
                <tr>
                    <td class="muted"><?= $r->line ?></td>
                    <td class="date"><?= row_dates($r) ?></td>
                    <td><?= esc($r->payee) ?></td>
                    <td class="muted"><?= esc($r->memo) ?></td>
                    <?= view('partials/amount', ['amount' => $r->amountMilli], ['saveData' => false]) ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>

        <details><summary>Righe grezze del file</summary>
            <div class="table-wrap"><table>
                <?php foreach ($preview->rawRows as $raw): ?>
                    <tr><?php foreach ($raw as $cell): ?><td><?= esc((string) $cell) ?></td><?php endforeach ?></tr>
                <?php endforeach ?>
            </table></div>
        </details>
    <?php endif ?>
<?php endif ?>
<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<?= view('partials/plan_account_js') ?>
<script>
(() => {
    const plan = document.getElementById('plan');
    const account = document.getElementById('account');
    const holding = document.getElementById('holding');
    plan.addEventListener('change', () => {
        account.dataset.selected = holding.dataset.selected = '';
        loadAccounts(plan, account, holding);
    });
    if (plan.value) loadAccounts(plan, account, holding);

    // shows the amount columns of the chosen mode; their values are kept, so switching back loses nothing
    const modes = document.querySelectorAll('input[name="amount_mode"]');
    function applyAmountMode() {
        const mode = document.querySelector('input[name="amount_mode"]:checked')?.value;
        if (!mode) return;
        document.querySelectorAll('[data-amount-mode]').forEach(el => {
            const on = el.dataset.amountMode === mode;
            el.hidden = !on;
            el.querySelector('input').required = on && (mode === 'single' || el.querySelector('[name="col_debit"]') !== null);
        });
    }
    modes.forEach(r => r.addEventListener('change', applyAmountMode));
    applyAmountMode();
})();
</script>
<?= $this->endSection() ?>
