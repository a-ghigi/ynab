<?php

namespace App\Controllers;

use App\Libraries\Ynab\YnabException;
use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use CodeIgniter\Exceptions\PageNotFoundException;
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

        return view('import/form', [
            'profiles'  => model(ImportProfileModel::class)->listByName(),
            'plans'     => $plans,
            'ynabError' => $error,
            'tolerance' => config(Ynab::class)->defaultToleranceDays,
        ]);
    }

    public function analyze()
    {
        $maxKb = config(Ynab::class)->maxUploadKb;
        $rules = [
            'profile_id' => 'required|is_natural_no_zero',
            'plan_id'    => 'required|max_length[36]',
            'account_id' => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'  => 'required|is_natural|less_than_equal_to[30]',
            'file'       => "uploaded[file]|max_size[file,{$maxKb}]|ext_in[file,csv,txt,xlsx]",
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
            );
        } catch (InvalidArgumentException|YnabException $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->to('import/' . $run['id']);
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
     * Recomputes the report with the current YNAB data, without reloading the file.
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

        try {
            $commit = service('reconcile')->commit($id, array_map('intval', $rows), array_map('intval', $moves), array_map('intval', $clears));
        } catch (InvalidArgumentException|DomainException|YnabException $e) {
            return redirect()->to('import/' . $id)->with('error', $e->getMessage());
        }

        $msg = "Inseriti {$commit['created']} movimenti su YNAB.";
        if ($commit['moved'] > 0) {
            $msg .= " Spostati {$commit['moved']} movimenti dall'account di appoggio.";
        }
        if ($commit['move_failed_ids'] !== []) {
            $msg .= ' ATTENZIONE: ' . count($commit['move_failed_ids']) . ' movimenti non risultano spostati da YNAB, controllali a mano.';
        }
        if ($commit['cleared'] > 0) {
            $msg .=  " Marcati cleared e approvati {$commit['cleared']} movimenti già presenti.";
        }
        if ($commit['clear_failed_ids'] !== []) {
            $msg .= ' ATTENZIONE: ' . count($commit['clear_failed_ids']) . ' movimenti non risultano marcati cleared e approvati da YNAB, controllali a mano.';
        }
        if ($commit['duplicate_import_ids'] !== []) {
            $msg .= ' ' . count($commit['duplicate_import_ids']) . ' già presenti (import_id duplicato) e ignorati.';
        }

        return redirect()->to('import/' . $id)->with('message', $msg);
    }
}
