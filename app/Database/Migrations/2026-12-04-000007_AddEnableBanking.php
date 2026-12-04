<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Enable Banking: bank sessions (consents) and their accounts, with the default YNAB accounts.
 */
class AddEnableBanking extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'session_id'    => ['type' => 'VARCHAR', 'constraint' => 64],
            'aspsp_name'    => ['type' => 'VARCHAR', 'constraint' => 200],
            'aspsp_country' => ['type' => 'VARCHAR', 'constraint' => 2],
            'valid_until'   => ['type' => 'DATETIME', 'null' => true],
            'raw_json'      => ['type' => 'MEDIUMTEXT', 'null' => true],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('session_id');
        $this->forge->createTable('bank_sessions');

        $this->forge->addField([
            'id'                         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'bank_session_id'            => ['type' => 'INT', 'unsigned' => true],
            'uid'                        => ['type' => 'VARCHAR', 'constraint' => 64],
            'identification_hash'        => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
            'iban'                       => ['type' => 'VARCHAR', 'constraint' => 34, 'null' => true],
            'name'                       => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'details'                    => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'currency'                   => ['type' => 'VARCHAR', 'constraint' => 3, 'null' => true],
            'default_plan_id'            => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'default_account_id'         => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'default_holding_account_id' => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
            'created_at'                 => ['type' => 'DATETIME', 'null' => true],
            'updated_at'                 => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('uid');
        $this->forge->addForeignKey('bank_session_id', 'bank_sessions', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('bank_accounts');
    }

    public function down(): void
    {
        $this->forge->dropTable('bank_accounts');
        $this->forge->dropTable('bank_sessions');
    }
}
