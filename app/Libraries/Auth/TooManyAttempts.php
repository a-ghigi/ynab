<?php

namespace App\Libraries\Auth;

use RuntimeException;

/**
 * Too many logins or reset requests: the user must wait before trying again.
 */
class TooManyAttempts extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Troppi tentativi. Riprova tra ' . self::minutes($retryAfter) . '.');
    }

    private static function minutes(int $seconds): string
    {
        $m = max(1, (int) ceil($seconds / 60));

        return $m === 1 ? 'un minuto' : "{$m} minuti";
    }
}
