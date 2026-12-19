<?php

namespace App\Controllers;

use App\Libraries\EnableBanking\EnableBankingException;
use App\Libraries\Ynab\YnabException;
use App\Models\BankAccountModel;
use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use Config\EnableBanking;
use Config\Ynab;
use DomainException;
use InvalidArgumentException;

class Import extends BaseController
{
    public function index()
    {
        $plans = [];
        $error = null;

        try {
            $plans = service('ynab')->getPlans();
        } catch (YnabException $e) {
            $error = $e->getMessage();
        }

        $bankAccount  = old('bank_account_id') ?? $this->request->getGet('bank_account_id');
        $profileId    = old('profile_id') ?? $this->request->getGet('profile_id');
        // hidden accounts are left out, unless asked for (the "Importa" link of the hidden list)
        $bankAccounts = array_values(array_filter(
            model(BankAccountModel::class)->listWithSession(),
            static fn (array $a): bool => empty($a['hidden']) || (string) $a['id'] === (string) $bankAccount,
        ));
        $config       = config(EnableBanking::class);

        // start date by account type: the chosen account, else the first one the form selects (expired ones are disabled)
        $selected = null;
        foreach ($bankAccounts as &$a) {
            $a['date_from'] = $config->defaultDateFrom($a['cash_account_type'] ?? null);
            $expired        = $a['valid_until'] && strtotime($a['valid_until']) < time();
            if ((string) $a['id'] === (string) $bankAccount || ($bankAccount === null && $selected === null && ! $expired)) {
                $selected = $a;
            }
        }
        unset($a);

        return view('import/form', [
            // hidden profiles are left out, unless asked for
            'profiles'     => array_values(array_filter(
                model(ImportProfileModel::class)->listOrdered(),
                static fn (array $p): bool => empty($p['hidden']) || (string) $p['id'] === (string) $profileId,
            )),
            'bankAccounts' => $bankAccounts,
            'plans'        => $plans,
            'ynabError'    => $error,
            'tolerance'    => config(Ynab::class)->defaultToleranceDays,
            'source'       => old('source') ?? ($bankAccount || $this->request->getGet('source') === 'bank' ? 'bank' : 'file'),
            'bankAccount'  => (string) $bankAccount,
            'profileId'    => (string) $profileId,
            'dateFrom'     => old('date_from') ?? ($selected['date_from'] ?? $config->defaultDateFrom(null)),
            'dateTo'       => old('date_to') ?? date('Y-m-d'),
        ]);
    }

    public function analyze()
    {
        if ($this->request->getPost('source') === 'bank') {
            return $this->analyzeBank();
        }

        $maxKb = config(Ynab::class)->maxUploadKb;
        $rules = [
            'profile_id' => 'required|is_natural_no_zero',
            'plan_id'    => 'required|max_length[36]',
            'account_id' => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'  => 'required|is_natural|less_than_equal_to[30]',
            'file'       => "uploaded[file]|max_size[file,{$maxKb}]|statement_file[file]",
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $profile = model(ImportProfileModel::class)->find((int) $this->request->getPost('profile_id'));
        if ($profile === null) {
            return redirect()->back()->withInput()->with('error', 'Profilo non trovato');
        }

        $file = $this->request->getFile('file');

        try {
            $run = service('reconcile')->analyze(
                $profile,
                $file->getTempName(),
                $file->getClientName(),
                (string) $this->request->getPost('plan_id'),
                (string) $this->request->getPost('account_id'),
                (int) $this->request->getPost('tolerance'),
                (string) $this->request->getPost('holding_account_id'),
                $this->flagRed(),
            );
        } catch (InvalidArgumentException|YnabException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        // the red flag choice becomes the default of the profile
        model(ImportProfileModel::class)->update($profile['id'], ['default_flag_red' => (int) $this->flagRed()]);

        return redirect()->to('import/' . $run['id']);
    }

    /**
     * Same as analyze(), with the movements read from a bank account linked through Enable Banking.
     */
    private function analyzeBank()
    {
        $rules = [
            'bank_account_id'    => 'required|is_natural_no_zero',
            'date_from'          => 'required|valid_date[Y-m-d]',
            'date_to'            => 'permit_empty|valid_date[Y-m-d]',
            'plan_id'            => 'required|max_length[36]',
            'account_id'         => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'          => 'required|is_natural|less_than_equal_to[30]',
        ];
        if (! $this->validate($rules)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $accounts    = model(BankAccountModel::class);
        $bankAccount = $accounts->findWithSession((int) $this->request->getPost('bank_account_id'));
        if ($bankAccount === null) {
            return redirect()->back()->withInput()->with('error', 'Conto bancario non trovato');
        }

        $planId    = (string) $this->request->getPost('plan_id');
        $accountId = (string) $this->request->getPost('account_id');
        $holdingId = (string) $this->request->getPost('holding_account_id');

        // the user is here: the bank must count this as a user access, not an unattended one
        service('enableBanking')->setPsu($this->request->getIPAddress(), (string) $this->request->getUserAgent());

        try {
            $run = service('reconcile')->analyzeBank(
                $bankAccount,
                (string) $this->request->getPost('date_from'),
                (string) $this->request->getPost('date_to'),
                $planId,
                $accountId,
                (int) $this->request->getPost('tolerance'),
                $holdingId,
                $this->flagRed(),
            );
        } catch (InvalidArgumentException|YnabException|EnableBankingException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        // the YNAB accounts chosen become the defaults of the bank account
        $accounts->update($bankAccount['id'], [
            'default_plan_id'            => $planId,
            'default_account_id'         => $accountId,
            'default_holding_account_id' => $holdingId !== '' ? $holdingId : null,
            'default_flag_red'           => (int) $this->flagRed(),
        ]);

        return redirect()->to('import/' . $run['id']);
    }

    /** "Flag rosso sui movimenti creati" checkbox. */
    private function flagRed(): bool
    {
        return (string) $this->request->getPost('flag_red') === '1';
    }

    public function show(int $id)
    {
        $run = model(ImportRunModel::class)->find($id);
        if ($run === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (($run['source'] ?? ImportRunModel::SOURCE_FILE) === ImportRunModel::SOURCE_SPLITWISE) {
            return redirect()->to('splitwise/' . $id);
        }

        return view('import/report', ['run' => $run]);
    }

    /**
     * Recomputes the report with the current YNAB data, without reloading the file (or the bank).
     */
    public function refresh(int $id)
    {
        try {
            service('reconcile')->refresh($id);
        } catch (InvalidArgumentException|YnabException $e) {
            return redirect()->to('import/' . $id)->with('error', $e->getMessage());
        }

        return redirect()->to('import/' . $id)->with('message', 'Report aggiornato con i dati attuali di YNAB.');
    }

    public function commit(int $id)
    {
        $rows  = (array) ($this->request->getPost('rows') ?? []);
        $moves = (array) ($this->request->getPost('move') ?? []);
        $clears = (array) ($this->request->getPost('clear') ?? []);
        // EUR amounts typed for the rows in another currency
        $amounts = array_map('strval', array_filter((array) ($this->request->getPost('amounts') ?? []), 'is_scalar'));

        try {
            $commit = service('reconcile')->commit($id, array_map('intval', $rows), array_map('intval', $moves), array_map('intval', $clears), $amounts);
        } catch (InvalidArgumentException|DomainException|YnabException $e) {
            return redirect()->to('import/' . $id)->with('error', $e->getMessage());
        }

        $msg = ($commit['created'] === 1 ? 'Inserito ' : 'Inseriti ') . plural($commit['created'], 'movimento', 'movimenti') . ' su YNAB.';
        if ($commit['moved'] > 0) {
            $msg .= ($commit['moved'] === 1 ? ' Spostato ' : ' Spostati ') . plural($commit['moved'], 'movimento', 'movimenti') . " dall'account di appoggio.";
        }
        if ($commit['move_failed_ids'] !== []) {
            $msg .= ' ATTENZIONE: ' . plural(count($commit['move_failed_ids']), 'movimento non risulta spostato', 'movimenti non risultano spostati') . ' da YNAB, controllali a mano.';
        }
        if ($commit['cleared'] > 0) {
            $msg .= ($commit['cleared'] === 1 ? ' Marcato cleared e approvato ' : ' Marcati cleared e approvati ') . plural($commit['cleared'], 'movimento già presente', 'movimenti già presenti') . '.';
        }
        if ($commit['clear_failed_ids'] !== []) {
            $msg .= ' ATTENZIONE: ' . plural(count($commit['clear_failed_ids']), 'movimento non risulta marcato cleared e approvato', 'movimenti non risultano marcati cleared e approvati') . ' da YNAB, controllali a mano.';
        }
        if ($commit['duplicate_import_ids'] !== []) {
            $msg .= ' ' . plural(count($commit['duplicate_import_ids']), 'già presente (import_id duplicato) e ignorato', 'già presenti (import_id duplicato) e ignorati') . '.';
        }
        if ($commit['unlinked'] > 0) {
            $msg .= ' ' . plural($commit['unlinked'], "creato senza import_id, perché YNAB l'avrebbe fuso", 'creati senza import_id, perché YNAB li avrebbe fusi') . ' con un movimento inserito a mano dello stesso importo.';
        }

        return redirect()->to('import/' . $id)->with('message', $msg);
    }
}
