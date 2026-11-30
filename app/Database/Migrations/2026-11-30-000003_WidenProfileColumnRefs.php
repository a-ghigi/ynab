<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bank exports can have long header names: widen the column reference fields.
 */
class WidenProfileColumnRefs extends Migration
{
    public function up(): void
    {
        $this->forge->modifyColumn('import_profiles', [
            'col_date'   => ['name' => 'col_date', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => false],
            'col_amount' => ['name' => 'col_amount', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'col_debit'  => ['name' => 'col_debit', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'col_credit' => ['name' => 'col_credit', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'col_payee'  => ['name' => 'col_payee', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'col_memo'   => ['name' => 'col_memo', 'type' => 'VARCHAR', 'constraint' => 1000, 'null' => true],
        ]);
    }

    public function down(): void
    {
        $this->forge->modifyColumn('import_profiles', [
            'col_date'   => ['name' => 'col_date', 'type' => 'VARCHAR', 'constraint' => 100, 'null' => false],
            'col_amount' => ['name' => 'col_amount', 'type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_debit'  => ['name' => 'col_debit', 'type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_credit' => ['name' => 'col_credit', 'type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_payee'  => ['name' => 'col_payee', 'type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'col_memo'   => ['name' => 'col_memo', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);
    }
}
