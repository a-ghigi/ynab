<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

/**
 * Loads an Enable Banking session saved as JSON (the response of POST /sessions),
 * e.g. by the old enablebanking.php script, without giving the consent again.
 */
class ImportBankSession extends BaseCommand
{
    protected $group       = 'Enable Banking';
    protected $name        = 'enablebanking:import-session';
    protected $description = 'Carica una sessione Enable Banking salvata in un file JSON.';
    protected $usage       = 'enablebanking:import-session <file.json> [<file.json> ...]';
    protected $arguments   = ['file.json' => 'Risposta di POST /sessions salvata su file'];

    public function run(array $params)
    {
        if ($params === []) {
            CLI::error('Specificare almeno un file JSON di sessione.');

            return EXIT_USER_INPUT;
        }

        foreach ($params as $file) {
            // spark runs from public/: relative paths are taken from the project root too
            if (! is_file($file) && is_file(ROOTPATH . $file)) {
                $file = ROOTPATH . $file;
            }
            $session = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (! is_array($session)) {
                CLI::error("{$file}: file mancante o JSON non valido.");

                return EXIT_ERROR;
            }

            try {
                $accounts = service('bankSessions')->store($session);
            } catch (Throwable $e) {
                CLI::error("{$file}: " . $e->getMessage());

                return EXIT_ERROR;
            }

            CLI::write(sprintf('%s: %s, %d conti, consenso fino al %s', basename($file), $session['aspsp']['name'] ?? '?', count($accounts), $session['access']['valid_until'] ?? '?'), 'green');
        }

        return EXIT_SUCCESS;
    }
}
