<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateImportProfiles extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'name'               => ['type' => 'VARCHAR', 'constraint' => 100],
            'file_type'          => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'auto'],
            'delimiter'          => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'auto'],
            'enclosure'          => ['type' => 'VARCHAR', 'constraint' => 1, 'default' => '"'],
            'encoding'           => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'UTF-8'],
            'skip_rows'          => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'has_header'         => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'col_date'           => ['type' => 'VARCHAR', 'constraint' => 100],
            'date_format'        => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'd/m/Y'],
            'amount_mode'        => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'single'],
            'col_amount'         => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_debit'          => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_credit'         => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'invert_sign'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'decimal_sep'        => ['type' => 'VARCHAR', 'constraint' => 1, 'default' => ','],
            'thousands_sep'      => ['type' => 'VARCHAR', 'constraint' => 1, 'default' => '.', 'null' => true],
            'col_payee'          => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_memo'           => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'default_plan_id'    => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'default_account_id' => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('name');
        $this->forge->createTable('import_profiles');
    }

    public function down(): void
    {
        $this->forge->dropTable('import_profiles');
    }
}
