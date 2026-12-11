<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Order of the linked bank accounts chosen by the user, and accounts hidden from the list and
 * from the import form. The order starts as the one shown so far (bank, name).
 */
class AddBankAccountOrder extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('bank_accounts', [
            'sort_order' => ['type' => 'INT', 'null' => true, 'after' => 'default_flag_red'],
            'hidden'     => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0, 'after' => 'sort_order'],
        ]);

        $rows = $this->db->table('bank_accounts')
            ->select('bank_accounts.id')
            ->join('bank_sessions', 'bank_sessions.id = bank_accounts.bank_session_id', 'left')
            ->orderBy('bank_sessions.aspsp_name')->orderBy('bank_accounts.name')->orderBy('bank_accounts.id')
            ->get()->getResultArray();
        foreach ($rows as $i => $row) {
            $this->db->table('bank_accounts')->where('id', $row['id'])->update(['sort_order' => $i + 1]);
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('bank_accounts', ['sort_order', 'hidden']);
    }
}
