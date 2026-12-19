<?php

namespace App\Controllers\Api;

use App\Models\BankAccountModel;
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

    /**
     * POST /api/import/analyze
     *  - file:  multipart file, profile_id, plan_id, account_id, tolerance
     *  - bank:  bank_account_id, date_from, [date_to], plan_id, account_id, tolerance (form or JSON)
     */
    public function analyze()
    {
        $input = $this->request->getJSON(true);
        $input = is_array($input) ? $input : $this->request->getPost();
        if (! empty($input['bank_account_id'])) {
            return $this->analyzeBank($input);
        }

        $maxKb = config(Ynab::class)->maxUploadKb;
        $rules = [
            'profile_id' => 'required|is_natural_no_zero',
            'plan_id'    => 'required|max_length[36]',
            'account_id' => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'  => 'permit_empty|is_natural|less_than_equal_to[30]',
            'file'       => "uploaded[file]|max_size[file,{$maxKb}]|statement_file[file]",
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
                filter_var($this->request->getPost('flag_red'), FILTER_VALIDATE_BOOLEAN),
            );

            return $this->respondCreated(['run' => $this->present($run)]);
        });
    }

    private function analyzeBank(array $input)
    {
        $rules = [
            'bank_account_id'    => 'required|is_natural_no_zero',
            'date_from'          => 'required|valid_date[Y-m-d]',
            'date_to'            => 'permit_empty|valid_date[Y-m-d]',
            'plan_id'            => 'required|max_length[36]',
            'account_id'         => 'required|max_length[36]',
            'holding_account_id' => 'permit_empty|max_length[36]',
            'tolerance'          => 'permit_empty|is_natural|less_than_equal_to[30]',
        ];
        if (! $this->validateData($input, $rules)) {
            return $this->failValidationErrors($this->validator->getErrors());
        }

        return $this->handle(function () use ($input) {
            $bankAccount = model(BankAccountModel::class)->findWithSession((int) $input['bank_account_id']);
            if ($bankAccount === null) {
                throw new InvalidArgumentException('Conto bancario non trovato');
            }
            $tolerance = $input['tolerance'] ?? null;
            service('enableBanking')->setPsu($this->request->getIPAddress(), (string) $this->request->getUserAgent());

            $run = service('reconcile')->analyzeBank(
                $bankAccount,
                (string) $input['date_from'],
                (string) ($input['date_to'] ?? ''),
                (string) $input['plan_id'],
                (string) $input['account_id'],
                $tolerance === null || $tolerance === '' ? config(Ynab::class)->defaultToleranceDays : (int) $tolerance,
                (string) ($input['holding_account_id'] ?? ''),
                filter_var($input['flag_red'] ?? false, FILTER_VALIDATE_BOOLEAN),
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

    /**
     * POST /api/import/{id}/commit  JSON {"rows": [index, ...], "move": [index, ...], "clear": [index, ...],
     * "amounts": {"index": "59.12", ...}}: amounts in EUR, required for the selected rows in another currency
     */
    public function commit(int $id)
    {
        $json  = $this->request->getJSON(true);
        $list  = static fn (string $k): array => is_array($json) && isset($json[$k]) && is_array($json[$k]) ? array_map('intval', $json[$k]) : [];

        $amounts = is_array($json) && isset($json['amounts']) && is_array($json['amounts'])
            ? array_map('strval', array_filter($json['amounts'], 'is_scalar'))
            : [];

        return $this->handle(fn () => $this->respond(['commit' => service('reconcile')->commit($id, $list('rows'), $list('move'), $list('clear'), $amounts)]));
    }

    private function present(array $run): array
    {
        $result = $run['result_json'];
        unset($run['rows_json'], $run['result_json']);

        return $run + $result;
    }
}
