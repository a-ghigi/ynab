<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bank account a run was read from, so "Nuovo import" can reopen the form on it.
 */
class AddRunBankAccount extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('import_runs', [
            'bank_account_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'profile_id'],
        ]);
        $this->forge->addForeignKey('bank_account_id', 'bank_accounts', 'id', 'CASCADE', 'SET NULL', 'import_runs_bank_account_id_foreign');
        $this->forge->processIndexes('import_runs');
    }

    public function down(): void
    {
        $this->forge->dropForeignKey('import_runs', 'import_runs_bank_account_id_foreign');
        $this->forge->dropColumn('import_runs', 'bank_account_id');
    }
}
