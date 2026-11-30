<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Optional holding account (e.g. Splitwise): red-flagged transactions there that match
 * a statement row are moved to the target account instead of creating a new one.
 */
class AddHoldingAccount extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('import_profiles', [
            'default_holding_account_id' => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true, 'after' => 'default_account_id'],
        ]);
        $this->forge->addColumn('import_runs', [
            'holding_account_id'   => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true, 'after' => 'account_name'],
            'holding_account_name' => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true, 'after' => 'holding_account_id'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('import_profiles', 'default_holding_account_id');
        $this->forge->dropColumn('import_runs', ['holding_account_id', 'holding_account_name']);
    }
}
