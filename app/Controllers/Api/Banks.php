<?php

namespace App\Controllers\Api;

use App\Models\BankAccountModel;

class Banks extends BaseApiController
{
    /** GET /api/banks/accounts: bank accounts linked through Enable Banking, in the order chosen on the Banche page */
    public function accounts()
    {
        return $this->handle(fn () => $this->respond(['accounts' => array_map(static fn (array $a): array => [
            'id'                         => (int) $a['id'],
            'label'                      => BankAccountModel::label($a),
            'bank'                       => $a['aspsp_name'],
            'name'                       => $a['details'] ?: $a['name'],
            'iban_last4'                 => $a['iban'] ? substr($a['iban'], -4) : null,
            'currency'                   => $a['currency'],
            'valid_until'                => $a['valid_until'],
            'default_plan_id'            => $a['default_plan_id'],
            'default_account_id'         => $a['default_account_id'],
            'default_holding_account_id' => $a['default_holding_account_id'],
            'hidden'                     => ! empty($a['hidden']),
        ], model(BankAccountModel::class)->listWithSession())]));
    }
}
