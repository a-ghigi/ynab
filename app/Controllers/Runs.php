<?php

namespace App\Controllers;

use App\Models\ImportRunModel;

class Runs extends BaseController
{
    public function index()
    {
        return view('runs/index', ['runs' => model(ImportRunModel::class)->listRecent(100)]);
    }
}
