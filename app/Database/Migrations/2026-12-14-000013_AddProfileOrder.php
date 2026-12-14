<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Order of the import profiles chosen by the user, and profiles hidden from the list and from
 * the import form. The order starts as the one shown so far (by name).
 */
class AddProfileOrder extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('import_profiles', [
            'sort_order' => ['type' => 'INT', 'null' => true, 'after' => 'default_flag_red'],
            'hidden'     => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0, 'after' => 'sort_order'],
        ]);

        $rows = $this->db->table('import_profiles')->select('id')->orderBy('name')->orderBy('id')->get()->getResultArray();
        foreach ($rows as $i => $row) {
            $this->db->table('import_profiles')->where('id', $row['id'])->update(['sort_order' => $i + 1]);
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('import_profiles', ['sort_order', 'hidden']);
    }
}
