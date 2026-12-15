<?php

namespace App\Commands;

use CodeIgniter\CLI\CLI;

/**
 * Reads a new password twice without echoing it, so it ends up neither on screen nor in the
 * shell history (never as a command argument). From a pipe it reads one line, once.
 */
trait ReadsPassword
{
    private function readNewPassword(string $email = ''): ?string
    {
        $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : stream_isatty(STDIN);

        $password = $this->readHidden('Password: ', $tty);
        if ($tty && $password !== $this->readHidden('Ripeti la password: ', $tty)) {
            CLI::error('Le due password non coincidono.');

            return null;
        }

        if (($error = service('auth')->passwordError($password, $email)) !== null) {
            CLI::error($error);

            return null;
        }

        return $password;
    }

    private function readHidden(string $prompt, bool $tty): string
    {
        if (! $tty) {
            return rtrim((string) fgets(STDIN), "\r\n");
        }

        fwrite(STDOUT, $prompt);
        shell_exec('stty -echo');

        try {
            $line = fgets(STDIN);
        } finally {
            shell_exec('stty echo');
            fwrite(STDOUT, PHP_EOL);
        }

        return rtrim((string) $line, "\r\n");
    }
}
