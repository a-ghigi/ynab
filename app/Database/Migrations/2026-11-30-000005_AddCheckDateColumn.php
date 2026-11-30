<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Optional second date column (e.g. operation date) used to define the statement
 * period and as an alternative date when matching YNAB transactions.
 */
class AddCheckDateColumn extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('import_profiles', [
            'col_check_date' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'col_date'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('import_profiles', 'col_check_date');
    }
}
