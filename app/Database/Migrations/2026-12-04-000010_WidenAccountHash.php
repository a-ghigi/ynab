<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The identification hash was cut at 128 characters, leaving only its first part (the names of the
 * fields hashed): accounts without IBAN (a card, a PayPal account) looked the same and overwrote
 * each other. The column takes the whole hash, rewritten from the stored sessions.
 */
class WidenAccountHash extends Migration
{
    public function up(): void
    {
        $this->forge->modifyColumn('bank_accounts', [
            'identification_hash' => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
        ]);

        // oldest session first: the latest one wins for an account seen in more sessions
        foreach ($this->db->table('bank_sessions')->select('raw_json')->orderBy('id')->get()->getResultArray() as $session) {
            foreach (json_decode((string) $session['raw_json'], true)['accounts'] ?? [] as $a) {
                if (! empty($a['uid']) && ! empty($a['identification_hash'])) {
                    $this->db->table('bank_accounts')
                        ->where('uid', (string) $a['uid'])
                        ->update(['identification_hash' => substr((string) $a['identification_hash'], 0, 512)]);
                }
            }
        }
    }

    public function down(): void
    {
        $this->db->query('UPDATE ' . $this->db->prefixTable('bank_accounts') . ' SET identification_hash = LEFT(identification_hash, 128)');
        $this->forge->modifyColumn('bank_accounts', [
            'identification_hash' => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => true],
        ]);
    }
}
