<?php

namespace App\Controllers;

use App\Libraries\Splitwise\SplitwiseException;
use App\Libraries\Ynab\YnabException;
use App\Models\ImportRunModel;
use App\Models\SplitwiseSettingsModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Splitwise as SplitwiseConfig;
use DomainException;
use InvalidArgumentException;

class Splitwise extends BaseController
{
    public function index()
    {
        if ($page = $this->apiKeyPage()) {
            return $page;
        }

        $settings = model(SplitwiseSettingsModel::class)->current();
        $complete = SplitwiseSettingsModel::isComplete($settings);
        $error    = null;
        $accounts = [];
        $groups   = [];

        if ($complete) {
            try {
                foreach (['src_account_id', 'sw_account_id'] as $field) {
                    $accounts[$field] = service('ynab')->findAccount($settings['plan_id'], $settings[$field])['name'] ?? '?';
                }
                $names = array_column(service('splitwise')->getGroups(), 'name', 'id');
                foreach ($settings['group_ids'] as $id) {
                    $groups[] = $names[$id] ?? "#{$id} (non trovato)";
                }
            } catch (SplitwiseException|YnabException $e) {
                $error = $e->getMessage();
            }
        }

        $days = config(SplitwiseConfig::class)->defaultDaysBack;

        return view('splitwise/form', [
            'complete' => $complete,
            'accounts' => $accounts,
            'groups'   => $groups,
            'error'    => $error,
            'since'    => model(ImportRunModel::class)->lastCreatedAt(ImportRunModel::SOURCE_SPLITWISE)
                ?? date('Y-m-d', strtotime("-{$days} days")),
        ]);
    }

    public function settings()
    {
        if ($page = $this->apiKeyPage()) {
            return $page;
        }

        $plans  = [];
        $groups = [];
        $errors = [];

        try {
            $plans = service('ynab')->getPlans();
        } catch (YnabException $e) {
            $errors[] = $e->getMessage();
        }

        try {
            $groups = service('splitwise')->getGroups();
        } catch (SplitwiseException $e) {
            $errors[] = $e->getMessage();
        }

        return view('splitwise/settings', [
            'settings'  => model(SplitwiseSettingsModel::class)->current(),
            'plans'     => $plans,
            'groups'    => $groups,
            'apiErrors' => $errors,
        ]);
    }

    public function saveSettings()
    {
        if (! service('splitwise')->isConfigured()) {
            return redirect()->to('splitwise/settings');
        }

        $rules = [
            'plan_id'        => 'required|max_length[36]',
            'src_account_id' => 'required|max_length[36]',
            'sw_account_id'  => 'required|max_length[36]|differs[src_account_id]',
            'group_ids'      => 'required',
            'group_ids.*'    => 'is_natural_no_zero',
        ];
        $messages = [
            'sw_account_id' => ['differs' => 'Il conto Splitwise deve essere diverso dal conto sorgente'],
            'group_ids'     => ['required' => 'Scegliere almeno un gruppo Splitwise'],
        ];
        if (! $this->validate($rules, $messages)) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        model(SplitwiseSettingsModel::class)->store([
            'plan_id'        => (string) $this->request->getPost('plan_id'),
            'src_account_id' => (string) $this->request->getPost('src_account_id'),
            'sw_account_id'  => (string) $this->request->getPost('sw_account_id'),
            'group_ids'      => array_values(array_unique(array_map('intval', (array) $this->request->getPost('group_ids')))),
        ]);

        return redirect()->to('splitwise')->with('message', 'Impostazioni Splitwise salvate');
    }

    public function analyze()
    {
        if (! service('splitwise')->isConfigured()) {
            return redirect()->to('splitwise/settings');
        }

        if (! $this->validate(['since' => 'required|valid_date[Y-m-d]'])) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        try {
            $run = service('splitwiseImport')->analyze((string) $this->request->getPost('since'));
        } catch (InvalidArgumentException|SplitwiseException|YnabException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to('splitwise/' . $run['id']);
    }

    public function show(int $id)
    {
        $run = model(ImportRunModel::class)->find($id);
        if ($run === null || ($run['source'] ?? null) !== ImportRunModel::SOURCE_SPLITWISE) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('splitwise/report', ['run' => $run]);
    }

    public function refresh(int $id)
    {
        if (! service('splitwise')->isConfigured()) {
            return redirect()->to('splitwise/settings');
        }

        try {
            service('splitwiseImport')->refresh($id);
        } catch (InvalidArgumentException|SplitwiseException|YnabException $e) {
            return redirect()->to('splitwise/' . $id)->with('error', $e->getMessage());
        }

        return redirect()->to('splitwise/' . $id)->with('message', 'Report aggiornato con i dati attuali di Splitwise e YNAB.');
    }

    public function commit(int $id)
    {
        $expenses = array_map('intval', (array) ($this->request->getPost('expenses') ?? []));

        try {
            $commit = service('splitwiseImport')->commit($id, $expenses);
        } catch (InvalidArgumentException|DomainException|YnabException $e) {
            return redirect()->to('splitwise/' . $id)->with('error', $e->getMessage());
        }

        $msg = ($commit['created'] === 1 ? 'Inserito ' : 'Inseriti ') . plural($commit['created'], 'movimento', 'movimenti') . ' su YNAB.';
        if ($commit['duplicate_import_ids'] !== []) {
            $msg .= ' ' . plural(count($commit['duplicate_import_ids']), 'già presente (import_id duplicato) e ignorato', 'già presenti (import_id duplicato) e ignorati') . '.';
        }

        return redirect()->to('splitwise/' . $id)->with('message', $msg);
    }

    /**
     * Without the API key nothing can be read from Splitwise: instructions page instead.
     */
    private function apiKeyPage(): ?string
    {
        if (service('splitwise')->isConfigured()) {
            return null;
        }

        return view('splitwise/api_key', [
            'envPath'   => ROOTPATH . '.env',
            'envExists' => is_file(ROOTPATH . '.env'),
        ]);
    }
}
