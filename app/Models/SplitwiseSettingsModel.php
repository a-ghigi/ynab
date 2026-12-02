<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Splitwise import settings: a single row.
 */
class SplitwiseSettingsModel extends Model
{
    protected $table         = 'splitwise_settings';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = ['plan_id', 'src_account_id', 'sw_account_id', 'group_ids'];
    protected array $casts   = [
        'id'        => 'int',
        'group_ids' => '?json-array',
    ];

    public static function defaults(): array
    {
        return ['plan_id' => null, 'src_account_id' => null, 'sw_account_id' => null, 'group_ids' => []];
    }

    public function current(): array
    {
        $row = $this->orderBy('id')->first();
        if ($row === null) {
            return self::defaults();
        }
        $row['group_ids'] = array_map('intval', $row['group_ids'] ?? []);

        return $row;
    }

    public static function isComplete(array $settings): bool
    {
        return ! empty($settings['plan_id']) && ! empty($settings['src_account_id'])
            && ! empty($settings['sw_account_id']) && ! empty($settings['group_ids']);
    }

    public function store(array $data): void
    {
        $row = $this->orderBy('id')->first();
        if ($row === null) {
            $this->insert($data);
        } else {
            $this->update($row['id'], $data);
        }
    }
}
