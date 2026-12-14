<?php

namespace App\Controllers;

use App\Libraries\Import\StatementParser;
use App\Libraries\Ynab\YnabException;
use App\Models\ImportProfileModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Ynab;
use InvalidArgumentException;

class Profiles extends BaseController
{
    private ImportProfileModel $profiles;

    public function __construct()
    {
        $this->profiles = model(ImportProfileModel::class);
    }

    public function index()
    {
        $profiles = $this->profiles->listOrdered();

        return view('profiles/index', [
            'profiles' => array_values(array_filter($profiles, static fn (array $p): bool => empty($p['hidden']))),
            'hidden'   => array_values(array_filter($profiles, static fn (array $p): bool => ! empty($p['hidden']))),
            // buttons to order and hide the profiles, and the hidden ones, only when asked
            'edit'     => $this->request->getGet('edit') === '1',
        ]);
    }

    /**
     * Moves a profile up or down in its list, hides it or shows it again.
     */
    public function order(int $id)
    {
        $this->findOr404($id);

        match ((string) $this->request->getPost('action')) {
            'up'    => $this->profiles->move($id, -1),
            'down'  => $this->profiles->move($id, 1),
            'hide'  => $this->profiles->setHidden($id, true),
            'show'  => $this->profiles->setHidden($id, false),
            default => null,
        };

        return redirect()->to('profiles?edit=1');
    }

    public function new()
    {
        return $this->form(ImportProfileModel::defaults());
    }

    public function create()
    {
        $data = ImportProfileModel::fromInput($this->request->getPost());
        if (! $this->profiles->insert($data)) {
            return redirect()->back()->withInput()->with('errors', $this->profiles->errors());
        }

        return redirect()->to('profiles')->with('message', 'Profilo creato');
    }

    public function edit(int $id)
    {
        return $this->form($this->findOr404($id));
    }

    public function update(int $id)
    {
        $this->findOr404($id);
        $data = ImportProfileModel::fromInput($this->request->getPost()) + ['id' => $id];
        if (! $this->profiles->update($id, $data)) {
            return redirect()->back()->withInput()->with('errors', $this->profiles->errors());
        }

        return redirect()->to('profiles')->with('message', 'Profilo aggiornato');
    }

    public function delete(int $id)
    {
        $this->findOr404($id);
        $this->profiles->delete($id);

        return redirect()->to('profiles')->with('message', 'Profilo eliminato');
    }

    /**
     * Parses an uploaded sample file with the saved profile and shows a preview.
     */
    public function test(int $id)
    {
        $profile = $this->findOr404($id);
        $maxKb   = config(Ynab::class)->maxUploadKb;

        if (! $this->validate(['file' => "uploaded[file]|max_size[file,{$maxKb}]|ext_in[file,csv,txt,xlsx]"])) {
            return redirect()->to("profiles/{$id}/edit")->with('errors', $this->validator->getErrors());
        }

        $file = $this->request->getFile('file');

        try {
            $parsed = (new StatementParser())->parse($file->getTempName(), $file->getClientExtension(), $profile);
        } catch (InvalidArgumentException $e) {
            return redirect()->to("profiles/{$id}/edit")->with('error', $e->getMessage());
        }

        return $this->form($profile, $parsed);
    }

    private function form(array $profile, $preview = null)
    {
        $plans = [];
        try {
            $plans = service('ynab')->getPlans();
        } catch (YnabException) {
            // the form works without YNAB; default plan/account just can't be chosen
        }

        return view('profiles/form', [
            'profile' => $profile,
            'plans'   => $plans,
            'preview' => $preview,
        ]);
    }

    private function findOr404(int $id): array
    {
        $profile = $this->profiles->find($id);
        if ($profile === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $profile;
    }
}
