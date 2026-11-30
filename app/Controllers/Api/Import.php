<?php

namespace App\Controllers\Api;

use App\Models\ImportProfileModel;
use App\Models\ImportRunModel;
use Config\Ynab;
use InvalidArgumentException;

class Import extends BaseApiController
{
    /** GET /api/runs */
    public function index()
    {
        return $this->respond(['runs' => model(ImportRunModel::class)->listRecent(100)]);
    }

    /** POST /api/import/analyze (multipart: file, profile_id, plan_id, account_id, tolerance) */
    public function analyze()
    {
        $maxKb = config(Ynab::class)->maxUploadKb;
        $rules = [
            'profile_id' => 'required|is_natural_no_zero',
            'plan_id'    => 'required|max_length[36]',
            'account_id' => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'  => 'permit_empty|is_natural|less_than_equal_to[30]',
            'file'       => "uploaded[file]|max_size[file,{$maxKb}]|ext_in[file,csv,txt,xlsx]",
        ];
        if (! $this->validate($rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        return $this->handle(function () {
            $profile = model(ImportProfileModel::class)->find((int) $this->request->getPost('profile_id'));
            if ($profile === null) {
                throw new InvalidArgumentException('Profilo non trovato');
            }

            $file      = $this->request->getFile('file');
            $tolerance = $this->request->getPost('tolerance');

            $run = service('reconcile')->analyze(
                $profile,
                $file->getTempName(),
                $file->getClientName(),
                (string) $this->request->getPost('plan_id'),
                (string) $this->request->getPost('account_id'),
                $tolerance === null || $tolerance === '' ? config(Ynab::class)->defaultToleranceDays : (int) $tolerance,
                (string) $this->request->getPost('holding_account_id'),
            );

            return $this->respondCreated(['run' => $this->present($run)]);
        });
    }

    /** GET /api/import/{id} */
    public function show(int $id)
    {
        $run = model(ImportRunModel::class)->find($id);

        return $run === null ? $this->failNotFound('Import non trovato') : $this->respond(['run' => $this->present($run)]);
    }

    /** POST /api/import/{id}/refresh: recompute the report with the current YNAB data */
    public function refresh(int $id)
    {
        return $this->handle(fn () => $this->respond(['run' => $this->present(service('reconcile')->refresh($id))]));
    }

    /** POST /api/import/{id}/commit  JSON {"rows": [index, ...], "move": [index, ...], "clear": [index, ...]} */
    public function commit(int $id)
    {
        $json  = $this->request->getJSON(true);
        $list  = static fn (string $k): array => is_array($json) && isset($json[$k]) && is_array($json[$k]) ? array_map('intval', $json[$k]) : [];

        return $this->handle(fn () => $this->respond(['commit' => service('reconcile')->commit($id, $list('rows'), $list('move'), $list('clear'))]));
    }

    private function present(array $run): array
    {
        $result = $run['result_json'];
        unset($run['rows_json'], $run['result_json']);

        return $run + $result;
    }
}
