<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Enable Banking sessions: one per consent given at a bank.
 */
class BankSessionModel extends Model
{
    protected $table         = 'bank_sessions';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['session_id', 'aspsp_name', 'aspsp_country', 'valid_until', 'raw_json'];
    protected array $casts   = [
        'id'       => 'int',
        'raw_json' => '?json-array',
    ];
}
