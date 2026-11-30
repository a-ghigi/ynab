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
        return $this->handle(fn () => $this->respond(['accounts' => service('ynab')->getAccounts($planId)]));
    }
}
