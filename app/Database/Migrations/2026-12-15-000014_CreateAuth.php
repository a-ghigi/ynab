<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Login: users, "keep me signed in" tokens, password reset links sent by email, and the
 * attempts counted to slow down password guessing and email flooding.
 *
 * Tokens are stored only as SHA-256 hashes: a copy of the database does not let anyone sign in.
 */
class CreateAuth extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'email'           => ['type' => 'VARCHAR', 'constraint' => 254],
            'password_hash'   => ['type' => 'VARCHAR', 'constraint' => 255],
            // raised when the password changes: sessions opened before end at their next request
            'session_version' => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'last_login_at'   => ['type' => 'DATETIME', 'null' => true],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
            'updated_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('email');
        $this->forge->createTable('users');

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'        => ['type' => 'INT', 'unsigned' => true],
            'selector'       => ['type' => 'CHAR', 'constraint' => 24],
            'validator_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'expires_at'     => ['type' => 'DATETIME'],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('selector');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('auth_remember_tokens');

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'user_id'    => ['type' => 'INT', 'unsigned' => true],
            'token_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'expires_at' => ['type' => 'DATETIME'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('auth_password_resets');

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            // e.g. "login-ip:<hash>": IPs and emails are hashed, the table is not a log of who tried
            'bucket'     => ['type' => 'CHAR', 'constraint' => 80],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['bucket', 'created_at']);
        $this->forge->createTable('auth_throttle');
    }

    public function down(): void
    {
        $this->forge->dropTable('auth_throttle');
        $this->forge->dropTable('auth_password_resets');
        $this->forge->dropTable('auth_remember_tokens');
        $this->forge->dropTable('users');
    }
}
