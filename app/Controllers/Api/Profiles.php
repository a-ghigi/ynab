<?php

namespace App\Controllers\Api;

use App\Models\ImportProfileModel;

class Profiles extends BaseApiController
{
    private ImportProfileModel $profiles;

    public function __construct()
    {
        $this->profiles = model(ImportProfileModel::class);
    }

    /** GET /api/profiles: profiles in the order chosen on the Profili page, hidden ones last */
    public function index()
    {
        return $this->respond(['profiles' => $this->profiles->listOrdered()]);
    }

    public function show($id = null)
    {
        $profile = $this->profiles->find((int) $id);

        return $profile === null ? $this->failNotFound('Profilo non trovato') : $this->respond(['profile' => $profile]);
    }

    public function create()
    {
        $data = ImportProfileModel::fromInput($this->input());
        $id   = $this->profiles->insert($data, true);
        if ($id === false) {
            return $this->failValidationErrors($this->profiles->errors());
        }

        return $this->respondCreated(['profile' => $this->profiles->find($id)]);
    }

    public function update($id = null)
    {
        $id = (int) $id;
        if ($this->profiles->find($id) === null) {
            return $this->failNotFound('Profilo non trovato');
        }
        $data = ImportProfileModel::fromInput($this->input()) + ['id' => $id];
        if (! $this->profiles->update($id, $data)) {
            return $this->failValidationErrors($this->profiles->errors());
        }

        return $this->respond(['profile' => $this->profiles->find($id)]);
    }

    public function delete($id = null)
    {
        $id = (int) $id;
        if ($this->profiles->find($id) === null) {
            return $this->failNotFound('Profilo non trovato');
        }
        $this->profiles->delete($id);

        return $this->respondDeleted(['id' => $id]);
    }

    private function input(): array
    {
        $json = $this->request->getJSON(true);

        return is_array($json) ? $json : (array) $this->request->getRawInput();
    }
}
