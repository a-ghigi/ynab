<?php

namespace App\Controllers\Api;

class Plans extends BaseApiController
{
    public function index()
    {
        return $this->handle(fn () => $this->respond(['plans' => service('ynab')->getPlans()]));
    }

    public function accounts(string $planId)
    {
        return $this->handle(function () use ($planId) {
            if ($this->request->getGet('refresh')) {
                service('ynab')->forgetAccounts($planId);
            }

            return $this->respond(['accounts' => service('ynab')->getAccounts($planId)]);
        });
    }
}
