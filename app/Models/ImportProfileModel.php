<?php

namespace App\Models;

use App\Models\Concerns\UserOrdered;
use CodeIgniter\Model;

class ImportProfileModel extends Model
{
    use UserOrdered;

    protected $table         = 'import_profiles';
    protected $returnType    = 'array';
    protected $useTimestamps = true;
    protected $allowedFields = [
        'name', 'file_type', 'delimiter', 'enclosure', 'encoding', 'skip_rows', 'has_header',
        'col_date', 'col_check_date', 'date_format', 'amount_mode', 'col_amount', 'col_debit', 'col_credit',
        'invert_sign', 'decimal_sep', 'thousands_sep', 'col_payee', 'col_memo',
        'default_plan_id', 'default_account_id', 'default_holding_account_id', 'default_flag_red',
        'sort_order', 'hidden',
    ];
    protected array $casts = [
        'id'          => 'int',
        'skip_rows'   => 'int',
        'has_header'  => 'int-bool',
        'invert_sign' => 'int-bool',
        'hidden'      => 'int-bool',
    ];
    protected $validationRules = [
        'id'            => 'permit_empty|is_natural_no_zero',
        'name'          => 'required|max_length[100]|is_unique[import_profiles.name,id,{id}]',
        'file_type'     => 'required|in_list[auto,csv,xlsx]',
        'delimiter'     => 'required|in_list[auto,semicolon,comma,tab,pipe]',
        'encoding'      => 'required|in_list[UTF-8,Windows-1252,ISO-8859-1]',
        'skip_rows'     => 'permit_empty|is_natural|less_than[1000]',
        'col_date'      => 'required|max_length[255]',
        'col_check_date' => 'permit_empty|max_length[255]',
        'date_format'   => 'required|max_length[20]',
        'amount_mode'   => 'required|in_list[single,debit_credit]',
        'col_amount'    => 'required_without[col_debit]|permit_empty|max_length[255]',
        'col_debit'     => 'permit_empty|max_length[255]',
        'col_credit'    => 'permit_empty|max_length[255]',
        'decimal_sep'   => 'required|regex_match[/^[.,]$/]',
        'thousands_sep' => 'permit_empty|regex_match[/^[., \']$/]',
        'col_payee'     => 'permit_empty|max_length[255]',
        'col_memo'      => 'permit_empty|max_length[1000]',

        'default_holding_account_id' => 'permit_empty|max_length[36]',
    ];

    /**
     * Profiles in the order chosen by the user: visible ones first, then hidden ones;
     * profiles never ordered (just created) go last, by name.
     */
    public function listOrdered(): array
    {
        return $this->orderBy('hidden')
            ->orderBy('sort_order IS NULL', '', false)
            ->orderBy('sort_order')
            ->orderBy('name')->orderBy('id')
            ->findAll();
    }

    /** Defaults used for a new profile (typical Italian bank export). */
    public static function defaults(): array
    {
        return [
            'name'               => '',
            'file_type'          => 'auto',
            'delimiter'          => 'auto',
            'enclosure'          => '"',
            'encoding'           => 'UTF-8',
            'skip_rows'          => 0,
            'has_header'         => true,
            'col_date'           => '',
            'col_check_date'     => '',
            'date_format'        => 'd/m/Y',
            'amount_mode'        => 'single',
            'col_amount'         => '',
            'col_debit'          => '',
            'col_credit'         => '',
            'invert_sign'        => false,
            'decimal_sep'        => ',',
            'thousands_sep'      => '.',
            'col_payee'          => '',
            'col_memo'           => '',
            'default_plan_id'    => '',
            'default_account_id' => '',
            // account where transactions to reconcile are parked with a red flag (e.g. Splitwise)
            'default_holding_account_id' => '',
        ];
    }

    /**
     * Extracts profile fields from request input (form or JSON); checkboxes default to false.
     */
    public static function fromInput(array $input): array
    {
        $data = [];
        foreach (self::defaults() as $field => $default) {
            if (is_bool($default)) {
                // bool, not 0/1: the 'int-bool' cast only accepts booleans on write
                $data[$field] = ! empty($input[$field]);
            } elseif (array_key_exists($field, $input)) {
                $data[$field] = is_string($input[$field]) ? trim($input[$field]) : $input[$field];
            } else {
                $data[$field] = $default;
            }
        }
        // spaces are meaningful only for the thousands separator / enclosure
        if (isset($input['thousands_sep']) && $input['thousands_sep'] === ' ') {
            $data['thousands_sep'] = ' ';
        }
        $data['enclosure'] = $data['enclosure'] === '' ? '"' : mb_substr($data['enclosure'], 0, 1);
        foreach (['default_plan_id', 'default_account_id', 'default_holding_account_id', 'col_check_date', 'col_amount', 'col_debit', 'col_credit', 'col_payee', 'col_memo', 'thousands_sep'] as $nullable) {
            if ($data[$nullable] === '') {
                $data[$nullable] = null;
            }
        }

        return $data;
    }
}
