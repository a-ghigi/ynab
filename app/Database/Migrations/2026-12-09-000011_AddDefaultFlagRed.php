<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Whether the transactions created by an import get the red flag, remembered per bank account
 * and per file profile: e.g. PayPal imported into a "to assign" account, then moved to the card
 * by the card import with that account as holding account.
 */
class AddDefaultFlagRed extends Migration
{
    public function up(): void
    {
        foreach (['bank_accounts', 'import_profiles'] as $table) {
            $this->forge->addColumn($table, [
                'default_flag_red' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0, 'after' => 'default_holding_account_id'],
            ]);
        }
    }

    public function down(): void
    {
        foreach (['bank_accounts', 'import_profiles'] as $table) {
            $this->forge->dropColumn($table, 'default_flag_red');
        }
    }
}
