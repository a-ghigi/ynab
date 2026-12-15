<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;

/**
 * Creates a user. There is no sign-up page: users are added only from the server.
 */
class UserCreate extends BaseCommand
{
    use ReadsPassword;

    protected $group       = 'Auth';
    protected $name        = 'auth:create-user';
    protected $description = 'Crea un utente che può accedere all\'app.';
    protected $usage       = 'auth:create-user <email>';
    protected $arguments   = ['email' => 'Indirizzo email, usato per accedere e per i link di cambio password'];

    public function run(array $params)
    {
        $email = $params[0] ?? CLI::prompt('Email', null, 'required');

        $password = $this->readNewPassword();
        if ($password === null) {
            return EXIT_USER_INPUT;
        }

        try {
            $id = service('auth')->createUser($email, $password);
        } catch (InvalidArgumentException $e) {
            CLI::error($e->getMessage());

            return EXIT_USER_INPUT;
        }

        CLI::write("Utente {$id} creato: {$email}", 'green');

        return EXIT_SUCCESS;
    }
}
