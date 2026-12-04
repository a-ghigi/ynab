<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Account type given by the bank (ISO 20022 cash account type, e.g. CACC current account, CARD card):
 * some banks allow a shorter history for cards. Filled from the sessions already stored.
 */
class AddBankAccountType extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('bank_accounts', [
            'cash_account_type' => ['type' => 'VARCHAR', 'constraint' => 4, 'null' => true, 'after' => 'currency'],
        ]);

        foreach ($this->db->table('bank_sessions')->select('raw_json')->get()->getResultArray() as $session) {
            foreach (json_decode((string) $session['raw_json'], true)['accounts'] ?? [] as $a) {
                if (! empty($a['uid']) && ! empty($a['cash_account_type'])) {
                    $this->db->table('bank_accounts')
                        ->where('uid', (string) $a['uid'])
                        ->update(['cash_account_type' => substr((string) $a['cash_account_type'], 0, 4)]);
                }
            }
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('bank_accounts', 'cash_account_type');
    }
}
