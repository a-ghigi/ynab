<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Splitwise import: settings (single row) and the source of each run.
 */
class AddSplitwise extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'plan_id'        => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'src_account_id' => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'sw_account_id'  => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'group_ids'      => ['type' => 'TEXT', 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('splitwise_settings');

        $this->forge->addColumn('import_runs', [
            'source' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'file', 'after' => 'id'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('import_runs', 'source');
        $this->forge->dropTable('splitwise_settings');
    }
}
