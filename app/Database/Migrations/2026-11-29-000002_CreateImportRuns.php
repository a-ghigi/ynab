<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateImportRuns extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'profile_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'plan_id'        => ['type' => 'VARCHAR', 'constraint' => 36],
            'account_id'     => ['type' => 'VARCHAR', 'constraint' => 36],
            'account_name'   => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'filename'       => ['type' => 'VARCHAR', 'constraint' => 255],
            'date_from'      => ['type' => 'DATE', 'null' => true],
            'date_to'        => ['type' => 'DATE', 'null' => true],
            'tolerance_days' => ['type' => 'INT', 'unsigned' => true, 'default' => 3],
            'rows_json'      => ['type' => 'LONGTEXT'],
            'result_json'    => ['type' => 'LONGTEXT'],
            'status'         => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'analyzed'],
            'created_count'  => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
            'updated_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('profile_id');
        $this->forge->addForeignKey('profile_id', 'import_profiles', 'id', 'CASCADE', 'SET NULL');
        $this->forge->createTable('import_runs');
    }

    public function down(): void
    {
        $this->forge->dropTable('import_runs');
    }
}
