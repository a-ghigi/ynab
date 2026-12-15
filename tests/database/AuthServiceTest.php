<?php

namespace Tests\Database;

use App\Database\Migrations\CreateAuth;
use App\Libraries\Auth\AuthService;
use App\Libraries\Auth\Throttle;
use App\Libraries\Auth\TooManyAttempts;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\I18n\Time;
use CodeIgniter\Session\Session;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Auth as AuthConfig;
use Config\Database;
use InvalidArgumentException;

// migration files are named by date, not by class: not autoloaded
require_once APPPATH . 'Database/Migrations/2026-12-15-000014_CreateAuth.php';

/**
 * Login, "keep me signed in" and reset links on an in-memory SQLite database.
 *
 * @internal
 */
final class AuthServiceTest extends CIUnitTestCase
{
    private const EMAIL    = 'me@example.com';
    private const PASSWORD = 'correct horse battery';

    private BaseConnection $conn;
    private Session $sess;
    private AuthService $auth;

    /** @var list<array<string, mixed>> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->conn = Database::connect('tests');
        (new CreateAuth(Database::forge('tests')))->up();

        $this->sess = service('session');
        $this->auth    = $this->newAuth();
        $this->auth->createUser(' Me@Example.com ', self::PASSWORD);

        Events::on('email', function (array $mail): void { $this->mails[] = $mail; });
        Time::setTestNow('2026-12-15 10:00:00');
    }

    protected function tearDown(): void
    {
        (new CreateAuth(Database::forge('tests')))->down();
        Events::removeAllListeners('email');
        Time::setTestNow();
        parent::tearDown();
    }

    private function newAuth(): AuthService
    {
        return new AuthService($this->conn, $this->sess, new AuthConfig(), new Throttle($this->conn));
    }

    /** A new browser: empty session, same database. */
    private function newBrowser(): void
    {
        $_SESSION   = [];
        $this->auth = $this->newAuth();
    }

    private function request(?string $rememberCookie): IncomingRequest
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('getCookie')->willReturn($rememberCookie);

        return $request;
    }

    private function login(string $password = self::PASSWORD, bool $remember = false, ?Response $response = null): bool
    {
        return $this->auth->attempt(self::EMAIL, $password, $remember, '10.0.0.1', $response ?? new Response(config('App')));
    }

    private function resetToken(): string
    {
        $mail = end($this->mails);
        $this->assertNotFalse($mail, 'no email sent');
        $this->assertMatchesRegularExpression('~/password/reset/([0-9a-f]{64})\s~', $mail['body']);
        preg_match('~/password/reset/([0-9a-f]{64})~', $mail['body'], $m);

        return $m[1];
    }

    public function testLoginWithRightPassword(): void
    {
        $this->assertNull($this->auth->user());
        $this->assertTrue($this->login());
        $this->assertSame(['id' => 1, 'email' => self::EMAIL], $this->auth->user());

        $row = $this->conn->table('users')->get()->getRowArray();
        $this->assertStringStartsWith('$argon2id$', $row['password_hash']);
        $this->assertSame('2026-12-15 10:00:00', $row['last_login_at']);
    }

    public function testEmailIsMatchedWithoutCaseOrSpaces(): void
    {
        $this->assertTrue($this->auth->attempt('  ME@example.COM', self::PASSWORD, false, '10.0.0.1', new Response(config('App'))));
    }

    public function testWrongPasswordOrUnknownEmailFails(): void
    {
        $this->assertFalse($this->login('wrong password!'));
        $this->assertFalse($this->auth->attempt('nobody@example.com', self::PASSWORD, false, '10.0.0.1', new Response(config('App'))));
        $this->assertFalse($this->auth->attempt('', '', false, '10.0.0.1', new Response(config('App'))));
        $this->assertNull($this->auth->user());
    }

    public function testTooManyFailuresBlockEvenTheRightPasswordForAWhile(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->login('wrong password!'));
        }

        try {
            $this->login();
            $this->fail('expected TooManyAttempts');
        } catch (TooManyAttempts $e) {
            $this->assertSame(900, $e->retryAfter);
            $this->assertSame('Troppi tentativi. Riprova tra 15 minuti.', $e->getMessage());
        }
        $this->assertNull($this->auth->user());

        // another IP is still allowed for this address
        $this->assertTrue($this->auth->attempt(self::EMAIL, self::PASSWORD, false, '10.0.0.2', new Response(config('App'))));

        $this->newBrowser();
        Time::setTestNow('2026-12-15 10:15:01');
        $this->assertTrue($this->login());
    }

    public function testSuccessfulLoginResetsTheFailuresOfThatIpAndAddress(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login('wrong password!');
        }
        $this->assertTrue($this->login());
        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->login('wrong password!'));
        }
        $this->assertTrue($this->login());
    }

    public function testKeepMeSignedInRotatesTheCookie(): void
    {
        $response = new Response(config('App'));
        $this->assertTrue($this->login(remember: true, response: $response));

        $cookie = $response->getCookie('remember');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHTTPOnly());
        $this->assertSame(Time::now()->getTimestamp() + 30 * 86400, $cookie->getExpiresTimestamp());
        $value = $cookie->getValue();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}:[0-9a-f]{64}$/', $value);
        // only the hash of the secret is stored
        $this->assertStringNotContainsString(explode(':', $value)[1], json_encode($this->conn->table('auth_remember_tokens')->get()->getResultArray()));

        $this->newBrowser();
        $response2 = new Response(config('App'));
        $this->assertTrue($this->auth->loginFromRemember($this->request($value), $response2));
        $this->assertSame(self::EMAIL, $this->auth->user()['email']);
        $newValue = $response2->getCookie('remember')->getValue();
        $this->assertNotSame($value, $newValue);
        $this->assertSame(1, $this->conn->table('auth_remember_tokens')->countAllResults());

        // the old cookie used again (stolen copy): every token of the user is revoked
        $this->newBrowser();
        $this->assertFalse($this->auth->loginFromRemember($this->request($value), new Response(config('App'))));
        $this->assertSame(0, $this->conn->table('auth_remember_tokens')->countAllResults());
        $this->assertFalse($this->auth->loginFromRemember($this->request($newValue), new Response(config('App'))));
    }

    public function testExpiredOrMalformedRememberCookieIsRefusedAndDeleted(): void
    {
        $response = new Response(config('App'));
        $this->login(remember: true, response: $response);
        $value = $response->getCookie('remember')->getValue();

        $this->newBrowser();
        foreach (['garbage', 'abc:def', str_repeat('a', 24) . ':' . str_repeat('b', 64)] as $bad) {
            $r = new Response(config('App'));
            $this->assertFalse($this->auth->loginFromRemember($this->request($bad), $r));
            $this->assertSame('', $r->getCookie('remember')->getValue(), 'cookie deleted');
        }
        $this->assertFalse($this->auth->loginFromRemember($this->request(null), new Response(config('App'))));

        Time::setTestNow('2027-01-14 10:00:01');
        $this->assertFalse($this->auth->loginFromRemember($this->request($value), new Response(config('App'))));
        $this->assertNull($this->auth->user());
    }

    public function testLogoutDeletesTheRememberToken(): void
    {
        $response = new Response(config('App'));
        $this->login(remember: true, response: $response);
        $value = $response->getCookie('remember')->getValue();

        $out = new Response(config('App'));
        $this->auth->logout($this->request($value), $out);
        $this->assertNull($this->auth->user());
        $this->assertSame('', $out->getCookie('remember')->getValue());
        $this->assertSame(0, $this->conn->table('auth_remember_tokens')->countAllResults());
    }

    public function testResetLinkChangesThePasswordOnceAndSignsOutEverywhere(): void
    {
        // a remembered login elsewhere, and this browser signed in
        $elsewhere = new Response(config('App'));
        $this->login(remember: true, response: $elsewhere);
        $this->assertNotNull($this->auth->user());

        $this->auth->sendResetLink(self::EMAIL, '10.0.0.9');
        $this->assertCount(1, $this->mails);
        $this->assertSame(self::EMAIL, $this->mails[0]['recipients'][0]);
        $this->assertStringContainsString('10.0.0.9', $this->mails[0]['body']);
        $token = $this->resetToken();
        $this->assertSame(0, $this->conn->table('auth_password_resets')->like('token_hash', $token)->countAllResults(), 'stored hashed');

        $this->assertSame(['id' => 1, 'email' => self::EMAIL], $this->auth->userForResetToken($token));

        try {
            $this->auth->resetPassword($token, 'short');
            $this->fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('La password deve avere almeno 12 caratteri.', $e->getMessage());
        }

        $this->auth->resetPassword($token, 'a brand new passphrase');
        $this->assertCount(2, $this->mails);
        $this->assertStringContainsString('cambiata', $this->mails[1]['body']);

        // single use; sessions and remembered logins ended
        $this->assertNull($this->auth->userForResetToken($token));
        $this->assertNull($this->auth->user());
        $this->assertSame(0, $this->conn->table('auth_remember_tokens')->countAllResults());
        $this->assertFalse($this->auth->loginFromRemember($this->request($elsewhere->getCookie('remember')->getValue()), new Response(config('App'))));

        $this->newBrowser();
        $this->assertFalse($this->login());
        $this->assertTrue($this->login('a brand new passphrase'));
    }

    public function testAnotherBrowserIsSignedOutAfterThePasswordChange(): void
    {
        $this->login();
        $otherSession = $_SESSION;

        $this->newBrowser();
        $this->auth->setPassword(1, 'a brand new passphrase');

        $_SESSION   = $otherSession;
        $this->auth = $this->newAuth();
        $this->assertNull($this->auth->user());
    }

    public function testResetLinkExpiresAndOnlyTheLastOneWorks(): void
    {
        $this->auth->sendResetLink(self::EMAIL, '10.0.0.1');
        $first = $this->resetToken();
        $this->auth->sendResetLink(self::EMAIL, '10.0.0.1');
        $second = $this->resetToken();

        $this->assertNull($this->auth->userForResetToken($first));
        $this->assertNotNull($this->auth->userForResetToken($second));
        $this->assertNotNull($this->auth->userForResetToken(strtoupper($second)));

        Time::setTestNow('2026-12-15 11:00:01');
        $this->assertNull($this->auth->userForResetToken($second));
        $this->expectException(InvalidArgumentException::class);
        $this->auth->resetPassword($second, 'a brand new passphrase');
    }

    public function testUnknownAddressGetsNoEmailButIsThrottledAlike(): void
    {
        $this->auth->sendResetLink('nobody@example.com', '10.0.0.1');
        $this->assertSame([], $this->mails);
        $this->assertNull($this->auth->userForResetToken(str_repeat('0', 64)));
        $this->assertNull($this->auth->userForResetToken('../../etc'));

        $this->auth->sendResetLink('nobody@example.com', '10.0.0.1');
        $this->auth->sendResetLink('nobody@example.com', '10.0.0.1');
        $this->expectException(TooManyAttempts::class);
        $this->auth->sendResetLink('nobody@example.com', '10.0.0.1');
    }

    public function testPasswordRules(): void
    {
        $this->assertSame('La password deve avere almeno 12 caratteri.', $this->auth->passwordError('elevenchars'));
        $this->assertNull($this->auth->passwordError('twelve chars'));
        $this->assertSame('La password è troppo facile da indovinare.', $this->auth->passwordError('aaaaaaaaaaaaaaaa'));
        $this->assertSame('La password è troppo facile da indovinare.', $this->auth->passwordError('Me@Example.com', 'me@example.com'));
        $this->assertSame('La password può avere al massimo 256 caratteri.', $this->auth->passwordError(str_repeat('abcd', 65)));
        $this->assertNull($this->auth->passwordError('àèìòù€ 12345 frase'));
    }

    public function testCreateUserChecksTheAddress(): void
    {
        $this->expectExceptionMessage('Esiste già un utente con questo indirizzo.');
        $this->auth->createUser('ME@example.com', 'another passphrase');
    }
}
