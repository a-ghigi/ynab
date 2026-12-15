<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Login, "keep me signed in" and password reset by email.
 */
class Auth extends BaseConfig
{
    /** Name shown in the emails. */
    public string $appName = 'YNAB Import';

    /** Days a "keep me signed in" cookie lasts; it is renewed (with a new token) at each use. */
    public int $rememberDays = 30;

    /** Name of the "keep me signed in" cookie (the Cookie config prefix is added). */
    public string $rememberCookie = 'remember';

    /** Minutes a password reset link stays valid. It works only once. */
    public int $resetMinutes = 60;

    public int $passwordMinLength = 12;

    /** Upper bound so a huge password cannot keep the server busy hashing it. */
    public int $passwordMaxLength = 256;

    /**
     * Failed logins allowed in a window, in seconds. Beyond, the login answers "try later"
     * without checking the password.
     *
     * @var array<string, array{0: int, 1: int}> bucket => [max, seconds]
     */
    public array $loginLimits = [
        'login-ip-email' => [5, 900],     // one address from one IP
        'login-ip'       => [20, 900],    // any address from one IP
        'login-email'    => [50, 3600],   // one address from many IPs
    ];

    /**
     * Password reset requests allowed in a window, whether the address exists or not.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public array $resetLimits = [
        'reset-email' => [3, 3600],
        'reset-ip'    => [10, 3600],
    ];
}
