<?php

namespace Tests\Feature;

use App\Libraries\Auth\AuthService;
use App\Libraries\Auth\TooManyAttempts;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Login pages and the auth filter, with the auth service mocked (AuthServiceTest tests it).
 *
 * @internal
 */
final class AuthPagesTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private AuthService&MockObject $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = $this->createMock(AuthService::class);
        Services::injectMock('auth', $this->auth);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Services::reset();
        unset($_COOKIE['csrf_cookie_name']);
    }

    /**
     * POST with a valid CSRF token, as the forms send it.
     */
    private function postForm(string $uri, array $data = [])
    {
        $token                       = bin2hex(random_bytes(16));
        $_COOKIE['csrf_cookie_name'] = $token;

        return $this->post($uri, $data + ['csrf_test_name' => $token]);
    }

    public function testFormsNeedTheCsrfToken(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->post('login', ['email' => 'me@example.com', 'password' => 'x']);
    }

    public function testPagesRedirectToLoginAndRememberWhereTo(): void
    {
        $result = $this->get('import?x=1');

        $result->assertRedirectTo(site_url('login'));
        $this->assertSame('import?x=1', $_SESSION['auth_return_to']);
    }

    public function testApiAnswers401(): void
    {
        $result = $this->get('api/plans');

        $result->assertStatus(401);
        $result->assertJSONExact(['error' => 'Accesso richiesto']);
    }

    public function testLoginPageIsOpenAndNotCached(): void
    {
        $result = $this->get('login');

        $result->assertOK();
        $result->assertSee('name="email"', null);
        $result->assertSee('autocomplete="current-password"', null);
        $result->assertSee('name="remember"', null);
        $result->assertSee('Password dimenticata?');
        $result->assertDontSee('Splitwise</a>');   // no menu before login
        $this->assertStringContainsString('no-store', $result->response()->getHeaderLine('Cache-Control'));
    }

    public function testLoginGoesBackToThePageAsked(): void
    {
        $this->auth->expects($this->once())->method('attempt')
            ->with('me@example.com', 'secret passphrase', true, $this->anything(), $this->anything())
            ->willReturn(true);

        $result = $this->withSession(['auth_return_to' => 'runs'])
            ->postForm('login', ['email' => 'me@example.com', 'password' => 'secret passphrase', 'remember' => '1']);

        $result->assertRedirectTo(site_url('runs'));
    }

    public function testLoginNeverRedirectsOffSite(): void
    {
        $this->auth->method('attempt')->willReturn(true);

        $result = $this->withSession(['auth_return_to' => '//evil.example/x'])
            ->postForm('login', ['email' => 'me@example.com', 'password' => 'secret passphrase']);

        $result->assertRedirectTo(site_url(''));
    }

    public function testWrongLoginSaysNotWhichPart(): void
    {
        $this->auth->method('attempt')->willReturn(false);

        $result = $this->postForm('login', ['email' => 'me@example.com', 'password' => 'nope']);

        $result->assertRedirectTo(site_url('login'));
        $result->assertSessionHas('error', 'Email o password non corretti.');
    }

    public function testThrottledLogin(): void
    {
        $this->auth->method('attempt')->willThrowException(new TooManyAttempts(120));

        $result = $this->postForm('login', ['email' => 'me@example.com', 'password' => 'nope']);

        $result->assertSessionHas('error', 'Troppi tentativi. Riprova tra 2 minuti.');
    }

    public function testForgotAnswersTheSameForAnyAddress(): void
    {
        $this->auth->expects($this->once())->method('sendResetLink')->with('who@example.com');

        $result = $this->postForm('password/forgot', ['email' => 'who@example.com']);

        $result->assertRedirectTo(site_url('login'));
        $result->assertSessionHas('message', 'Se l\'indirizzo è registrato, riceverai a breve un\'email con il link per cambiare la password. Il link vale 60 minuti.');
    }

    public function testResetLinkMovesTheTokenOutOfTheUrl(): void
    {
        $token  = str_repeat('ab', 32);
        $result = $this->get('password/reset/' . $token);

        $result->assertRedirectTo(site_url('password/reset'));
        $this->assertSame($token, $_SESSION['auth_reset_token']);
    }

    public function testResetFormNeedsAValidToken(): void
    {
        $this->auth->method('userForResetToken')->willReturnMap([
            ['good', ['id' => 1, 'email' => 'me@example.com']],
            ['', null],
        ]);

        $this->get('password/reset')->assertRedirectTo(site_url('password/forgot'));

        $result = $this->withSession(['auth_reset_token' => 'good'])->get('password/reset');
        $result->assertOK();
        $result->assertSee('me@example.com');
        $result->assertSee('autocomplete="new-password"', null);
    }

    public function testResetChecksTheTwoPasswords(): void
    {
        $this->auth->expects($this->never())->method('resetPassword');

        $result = $this->withSession(['auth_reset_token' => 'good'])
            ->postForm('password/reset', ['password' => 'one long passphrase', 'password_confirm' => 'another passphrase']);

        $result->assertSessionHas('error', 'Le due password non coincidono.');
    }

    public function testResetSignsOutAndSendsToLogin(): void
    {
        $this->auth->expects($this->once())->method('resetPassword')->with('good', 'one long passphrase');
        $this->auth->expects($this->once())->method('logout');

        $result = $this->withSession(['auth_reset_token' => 'good'])
            ->postForm('password/reset', ['password' => 'one long passphrase', 'password_confirm' => 'one long passphrase']);

        $result->assertRedirectTo(site_url('login'));
        $this->assertArrayNotHasKey('auth_reset_token', $_SESSION);
    }

    public function testSignedInSeesMenuAndAccount(): void
    {
        $this->auth->method('user')->willReturn(['id' => 1, 'email' => 'me@example.com']);

        $result = $this->get('account');
        $result->assertOK();
        $result->assertSee('Splitwise</a>');
        $result->assertSee('action="' . site_url('logout') . '"', null);
        $this->assertStringContainsString('no-store', $result->response()->getHeaderLine('Cache-Control'));
    }

    public function testAccountSendsTheLinkToTheUsersOwnAddress(): void
    {
        $this->auth->method('user')->willReturn(['id' => 1, 'email' => 'me@example.com']);
        $this->auth->expects($this->once())->method('sendResetLink')->with('me@example.com');

        $result = $this->postForm('account/password', ['email' => 'other@example.com']);

        $result->assertRedirectTo(site_url('account'));
        $result->assertSessionHas('message', 'Ti abbiamo inviato il link per cambiare la password a me@example.com. Il link vale 60 minuti.');
    }

    public function testLogout(): void
    {
        $this->auth->method('user')->willReturn(['id' => 1, 'email' => 'me@example.com']);
        $this->auth->expects($this->once())->method('logout');

        $this->postForm('logout')->assertRedirectTo(site_url('login'));
    }
}
