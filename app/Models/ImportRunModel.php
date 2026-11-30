<?php

namespace App\Models;

use CodeIgniter\Model;

class ImportRunModel extends Model
{
    public const STATUS_ANALYZED  = 'analyzed';
    public const STATUS_COMMITTED = 'committed';

    protected $table         = 'import_runs';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'profile_id', 'plan_id', 'account_id', 'account_name', 'holding_account_id', 'holding_account_name',
        'filename', 'date_from', 'date_to',
        'tolerance_days', 'rows_json', 'result_json', 'status', 'created_count',
    ];
    protected array $casts = [
        'id'             => 'int',
        'profile_id'     => '?int',
        'tolerance_days' => 'int',
        'created_count'  => 'int',
        'rows_json'      => 'json-array',
        'result_json'    => 'json-array',
    ];

    /** Lightweight listing without the big JSON columns. */
    public function listRecent(int $limit = 50): array
    {
        return $this->builder()
            ->select('import_runs.id, import_runs.filename, import_runs.account_name, import_runs.date_from, import_runs.date_to, import_runs.status, import_runs.created_count, import_runs.created_at, import_profiles.name AS profile_name')
            ->join('import_profiles', 'import_profiles.id = import_runs.profile_id', 'left')
            ->orderBy('import_runs.id', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }
}
