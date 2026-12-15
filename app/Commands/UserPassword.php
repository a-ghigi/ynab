<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Sets a user's password from the server, e.g. when the email does not arrive.
 * Signs the user out everywhere.
 */
class UserPassword extends BaseCommand
{
    use ReadsPassword;

    protected $group       = 'Auth';
    protected $name        = 'auth:set-password';
    protected $description = 'Imposta la password di un utente e chiude tutte le sue sessioni.';
    protected $usage       = 'auth:set-password <email>';
    protected $arguments   = ['email' => 'Indirizzo email dell\'utente'];

    public function run(array $params)
    {
        $email = $params[0] ?? CLI::prompt('Email', null, 'required');
        $auth  = service('auth');
        $user  = $auth->findUserByEmail($email);
        if ($user === null) {
            CLI::error("Nessun utente con l'indirizzo {$email}.");

            return EXIT_USER_INPUT;
        }

        $password = $this->readNewPassword($user['email']);
        if ($password === null) {
            return EXIT_USER_INPUT;
        }

        $auth->setPassword((int) $user['id'], $password);
        CLI::write("Password di {$user['email']} cambiata, sessioni chiuse.", 'green');

        return EXIT_SUCCESS;
    }
}
