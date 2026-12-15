<?php

namespace App\Libraries\Auth;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use CodeIgniter\Session\Session;
use Config\Auth as AuthConfig;
use InvalidArgumentException;

/**
 * Login with email and password, "keep me signed in" and password reset by email.
 *
 * - Passwords: Argon2id (bcrypt where missing), rehashed at login when the algorithm changes.
 * - Login errors never say whether the address exists, and take the same time either way.
 * - The session id changes at login (no session fixation); a password change ends every
 *   other session and every "keep me signed in" cookie.
 * - "Keep me signed in": cookie "selector:validator", only the validator's hash is stored,
 *   compared in constant time and replaced at each use. A known selector with a wrong
 *   validator means the cookie was copied: all the user's tokens are revoked.
 * - Reset links: 256-bit random token, stored hashed, valid for Config\Auth::$resetMinutes,
 *   single use, the previous link stops working when a new one is asked.
 */
class AuthService
{
    private const SESSION_USER    = 'auth_user_id';
    private const SESSION_VERSION = 'auth_version';

    /** @var array<string, mixed>|false|null false = looked up, nobody signed in */
    private array|false|null $user = null;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Session $session,
        private readonly AuthConfig $config,
        private readonly Throttle $throttle,
    ) {
    }

    // --- current user -------------------------------------------------------------

    /**
     * The signed-in user, or null. A session left from before a password change is closed.
     *
     * @return array{id: int, email: string}|null
     */
    public function user(): ?array
    {
        if ($this->user === null) {
            $this->user = false;
            $id         = $this->session->get(self::SESSION_USER);
            if ($id !== null) {
                $row = $this->findUser((int) $id);
                if ($row !== null && (int) $row['session_version'] === (int) $this->session->get(self::SESSION_VERSION)) {
                    $this->user = $row;
                } else {
                    $this->session->remove([self::SESSION_USER, self::SESSION_VERSION]);
                }
            }
        }

        return $this->user === false ? null : ['id' => (int) $this->user['id'], 'email' => $this->user['email']];
    }

    /**
     * Signs in from the "keep me signed in" cookie, if there is a valid one.
     */
    public function loginFromRemember(RequestInterface $request, ResponseInterface $response): bool
    {
        $cookie = (string) $request->getCookie($this->rememberCookieName());
        if ($cookie === '') {
            return false;
        }

        $parts = explode(':', $cookie);
        if (count($parts) !== 2 || ! ctype_xdigit($parts[0]) || strlen($parts[0]) !== 24 || ! ctype_xdigit($parts[1]) || strlen($parts[1]) !== 64) {
            $this->forgetRememberCookie($response);

            return false;
        }
        [$selector, $validator] = $parts;

        $token = $this->db->table('auth_remember_tokens')->where('selector', $selector)->get()->getRowArray();
        if ($token === null) {
            $this->forgetRememberCookie($response);

            return false;
        }

        if (! hash_equals($token['validator_hash'], hash('sha256', $validator))) {
            // the selector is right but the secret is not: someone else used this cookie first
            log_message('warning', 'Auth: cookie "mantieni l\'accesso" riusato per l\'utente {id}, tutti i suoi token revocati', ['id' => $token['user_id']]);
            $this->db->table('auth_remember_tokens')->where('user_id', $token['user_id'])->delete();
            $this->forgetRememberCookie($response);

            return false;
        }

        $user = $this->findUser((int) $token['user_id']);
        if ($user === null || strtotime($token['expires_at']) < Time::now()->getTimestamp()) {
            $this->db->table('auth_remember_tokens')->where('id', $token['id'])->delete();
            $this->forgetRememberCookie($response);

            return false;
        }

        $this->startSession($user);
        // same selector, new secret: whoever shows the old secret again is detected above
        $this->remember((int) $user['id'], $response, $selector);

        return true;
    }

    // --- login / logout -----------------------------------------------------------

    /**
     * @throws TooManyAttempts
     */
    public function attempt(string $email, string $password, bool $remember, string $ip, ResponseInterface $response): bool
    {
        $email   = self::normalizeEmail($email);
        $buckets = [
            'login-ip-email' => Throttle::bucket('login-ip-email', $ip, $email),
            'login-ip'       => Throttle::bucket('login-ip', $ip),
            'login-email'    => Throttle::bucket('login-email', $email),
        ];
        $limits = [];
        foreach ($this->config->loginLimits as $name => $limit) {
            $limits[$buckets[$name]] = $limit;
        }

        if (($wait = $this->throttle->retryAfter($limits)) > 0) {
            throw new TooManyAttempts($wait);
        }

        $user = $email === '' ? null : $this->db->table('users')->where('email', $email)->get()->getRowArray();
        // without the user, verify against a dummy hash anyway: same time, no hint the address is unknown
        $ok = password_verify($password, $user['password_hash'] ?? self::dummyHash()) && $user !== null;

        if (! $ok) {
            $this->throttle->hit(array_values($buckets));
            log_message('notice', 'Auth: accesso fallito da {ip}', ['ip' => $ip]);

            return false;
        }

        $this->throttle->clear([$buckets['login-ip-email']]);

        $update = ['last_login_at' => Time::now()->toDateTimeString()];
        if (password_needs_rehash($user['password_hash'], self::algorithm())) {
            $update['password_hash'] = password_hash($password, self::algorithm());
        }
        $this->db->table('users')->where('id', $user['id'])->update($update);

        $this->startSession($user);
        if ($remember) {
            $this->remember((int) $user['id'], $response);
        }
        $this->pruneExpired();

        return true;
    }

    public function logout(RequestInterface $request, ResponseInterface $response): void
    {
        $cookie = (string) $request->getCookie($this->rememberCookieName());
        $parts  = explode(':', $cookie);
        if (count($parts) === 2 && ctype_xdigit($parts[0])) {
            $this->db->table('auth_remember_tokens')->where('selector', $parts[0])->delete();
        }
        $this->forgetRememberCookie($response);

        $this->session->remove([self::SESSION_USER, self::SESSION_VERSION]);
        $this->session->regenerate(true);
        $this->user = false;
    }

    // --- password reset -------------------------------------------------------------

    /**
     * Emails a reset link if the address belongs to a user. Says nothing either way.
     *
     * @throws TooManyAttempts
     */
    public function sendResetLink(string $email, string $ip): void
    {
        $email   = self::normalizeEmail($email);
        $buckets = [
            'reset-email' => Throttle::bucket('reset-email', $email),
            'reset-ip'    => Throttle::bucket('reset-ip', $ip),
        ];
        $limits = [];
        foreach ($this->config->resetLimits as $name => $limit) {
            $limits[$buckets[$name]] = $limit;
        }
        if (($wait = $this->throttle->retryAfter($limits)) > 0) {
            throw new TooManyAttempts($wait);
        }
        $this->throttle->hit(array_values($buckets));

        $user = $email === '' ? null : $this->db->table('users')->where('email', $email)->get()->getRowArray();
        if ($user === null) {
            log_message('notice', 'Auth: link di reset chiesto per un indirizzo sconosciuto da {ip}', ['ip' => $ip]);

            return;
        }

        $token = bin2hex(random_bytes(32));
        $this->db->transStart();
        $this->db->table('auth_password_resets')->where('user_id', $user['id'])->delete();
        $this->db->table('auth_password_resets')->insert([
            'user_id'    => $user['id'],
            'token_hash' => hash('sha256', $token),
            'expires_at' => Time::now()->addMinutes($this->config->resetMinutes)->toDateTimeString(),
            'created_at' => Time::now()->toDateTimeString(),
        ]);
        $this->db->transComplete();

        $this->mail($user['email'], 'Cambio password ' . $this->config->appName, view('emails/reset_link', [
            'appName' => $this->config->appName,
            'link'    => site_url('password/reset/' . $token),
            'minutes' => $this->config->resetMinutes,
            'ip'      => $ip,
        ], ['debug' => false]));
    }

    /**
     * The user a reset token belongs to, if the token is valid and not expired.
     *
     * @return array{id: int, email: string}|null
     */
    public function userForResetToken(string $token): ?array
    {
        $row = $this->findResetToken($token);

        return $row === null ? null : ['id' => (int) $row['user_id'], 'email' => $row['email']];
    }

    /**
     * Sets the new password, uses up the link and ends every session and remembered login.
     *
     * @throws InvalidArgumentException invalid token or password
     */
    public function resetPassword(string $token, string $password): void
    {
        $row = $this->findResetToken($token);
        if ($row === null) {
            throw new InvalidArgumentException('Il link non è valido o è scaduto. Chiedine uno nuovo.');
        }
        if (($error = $this->passwordError($password, $row['email'])) !== null) {
            throw new InvalidArgumentException($error);
        }

        $this->setPassword((int) $row['user_id'], $password);
        $this->mail($row['email'], 'Password cambiata ' . $this->config->appName, view('emails/password_changed', [
            'appName' => $this->config->appName,
            'when'    => Time::now()->format('d/m/Y H:i'),
            'link'    => site_url('password/forgot'),
        ], ['debug' => false]));
    }

    // --- users ------------------------------------------------------------------------

    /**
     * @throws InvalidArgumentException
     */
    public function createUser(string $email, string $password): int
    {
        $email = self::normalizeEmail($email);
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Indirizzo email non valido.');
        }
        if ($this->db->table('users')->where('email', $email)->countAllResults() > 0) {
            throw new InvalidArgumentException('Esiste già un utente con questo indirizzo.');
        }
        if (($error = $this->passwordError($password, $email)) !== null) {
            throw new InvalidArgumentException($error);
        }

        $now = Time::now()->toDateTimeString();
        $this->db->table('users')->insert([
            'email'           => $email,
            'password_hash'   => password_hash($password, self::algorithm()),
            'session_version' => 1,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Sets a new password and signs the user out everywhere.
     */
    public function setPassword(int $userId, string $password): void
    {
        $this->db->transStart();
        $this->db->table('users')->where('id', $userId)
            ->set('password_hash', password_hash($password, self::algorithm()))
            ->set('session_version', 'session_version + 1', false)
            ->set('updated_at', Time::now()->toDateTimeString())
            ->update();
        $this->db->table('auth_remember_tokens')->where('user_id', $userId)->delete();
        $this->db->table('auth_password_resets')->where('user_id', $userId)->delete();
        $this->db->transComplete();

        if ((int) $this->session->get(self::SESSION_USER) === $userId) {
            $this->session->remove([self::SESSION_USER, self::SESSION_VERSION]);
            $this->user = null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserByEmail(string $email): ?array
    {
        return $this->db->table('users')->where('email', self::normalizeEmail($email))->get()->getRowArray();
    }

    /**
     * Why the password cannot be used, or null if it can.
     */
    public function passwordError(string $password, string $email = ''): ?string
    {
        $length = mb_strlen($password);
        if ($length < $this->config->passwordMinLength) {
            return "La password deve avere almeno {$this->config->passwordMinLength} caratteri.";
        }
        if ($length > $this->config->passwordMaxLength) {
            return "La password può avere al massimo {$this->config->passwordMaxLength} caratteri.";
        }
        if (! mb_check_encoding($password, 'UTF-8')) {
            return 'La password contiene caratteri non validi.';
        }
        if (strtolower(trim($password)) === self::normalizeEmail($email) || count(array_unique(mb_str_split($password))) < 4) {
            return 'La password è troppo facile da indovinare.';
        }
        if (! self::algorithmKeepsAll($password)) {
            return 'La password è troppo lunga.';
        }

        return null;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    // --- internals ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     */
    private function startSession(array $user): void
    {
        $this->session->regenerate(true);
        $this->session->set([
            self::SESSION_USER    => (int) $user['id'],
            self::SESSION_VERSION => (int) $user['session_version'],
        ]);
        $this->user = $user;
    }

    /**
     * Issues a "keep me signed in" cookie, or renews the token of $selector with a new secret.
     */
    private function remember(int $userId, ResponseInterface $response, ?string $selector = null): void
    {
        $validator = bin2hex(random_bytes(32));
        $seconds   = $this->config->rememberDays * 86400;
        $row       = [
            'validator_hash' => hash('sha256', $validator),
            'expires_at'     => Time::now()->addSeconds($seconds)->toDateTimeString(),
        ];

        if ($selector !== null) {
            $this->db->table('auth_remember_tokens')->where('selector', $selector)->update($row);
        } else {
            $selector = bin2hex(random_bytes(12));
            $this->db->table('auth_remember_tokens')->insert($row + [
                'user_id'    => $userId,
                'selector'   => $selector,
                'created_at' => Time::now()->toDateTimeString(),
            ]);
        }

        // secure / SameSite / prefix from Config\Cookie; always HttpOnly
        $response->setCookie([
            'name'     => $this->config->rememberCookie,
            'value'    => $selector . ':' . $validator,
            'expire'   => $seconds,
            'httponly' => true,
        ]);
    }

    private function forgetRememberCookie(ResponseInterface $response): void
    {
        $response->deleteCookie($this->config->rememberCookie, '', '/', config('Cookie')->prefix);
    }

    private function rememberCookieName(): string
    {
        return config('Cookie')->prefix . $this->config->rememberCookie;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUser(int $id): ?array
    {
        return $this->db->table('users')->where('id', $id)->get()->getRowArray();
    }

    /**
     * @return array<string, mixed>|null reset row joined with the user's email
     */
    private function findResetToken(string $token): ?array
    {
        if (strlen($token) !== 64 || ! ctype_xdigit($token)) {
            return null;
        }

        $row = $this->db->table('auth_password_resets r')
            ->select('r.user_id, r.expires_at, u.email')
            ->join('users u', 'u.id = r.user_id')
            ->where('r.token_hash', hash('sha256', strtolower($token)))
            ->get()->getRowArray();

        return $row !== null && strtotime($row['expires_at']) >= Time::now()->getTimestamp() ? $row : null;
    }

    private function pruneExpired(): void
    {
        $now = Time::now()->toDateTimeString();
        $this->db->table('auth_remember_tokens')->where('expires_at <', $now)->delete();
        $this->db->table('auth_password_resets')->where('expires_at <', $now)->delete();
    }

    private function mail(string $to, string $subject, string $body): void
    {
        $email = service('email');
        $email->clear(true);
        $from = config('Email')->fromEmail;
        if ($from === '') {
            // without email.fromEmail in .env: noreply@ the site's own domain
            $from = 'noreply@' . preg_replace('/^www\./', '', (string) parse_url(config('App')->baseURL, PHP_URL_HOST));
        }
        $email->setFrom($from, config('Email')->fromName !== '' ? config('Email')->fromName : $this->config->appName);
        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($body);
        if (! $email->send(false)) {
            log_message('error', 'Auth: invio email fallito: {debug}', ['debug' => $email->printDebugger(['headers'])]);
        }
    }

    private static function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /** bcrypt reads only the first 72 bytes: a longer password would be partly ignored. */
    private static function algorithmKeepsAll(string $password): bool
    {
        return self::algorithm() !== PASSWORD_BCRYPT || strlen($password) <= 72;
    }

    /**
     * A fixed hash with PHP's default Argon2id cost, of a random string nobody knows: verifying
     * against it costs what verifying a real password does. Generating one per request would
     * cost double and show that the address is unknown.
     */
    private static function dummyHash(): string
    {
        return '$argon2id$v=19$m=65536,t=4,p=1$ay9TQ3VYM1VNbmtYa3V0bw$MFJoidJAnXhRBdHLcj+4XmX7yLFzmxVhM1+K1V0tPnY';
    }
}
