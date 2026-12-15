<?php

namespace Tests\Feature;

use App\Filters\Hsts;
use App\Libraries\Auth\AuthService;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;

/**
 * @internal
 */
final class HstsTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        Services::injectMock('auth', $this->createMock(AuthService::class));   // nobody signed in
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Services::reset();
        Factories::reset('config');
        unset($_SERVER['HTTPS']);
    }

    private function https(bool $force): void
    {
        $config                            = config(App::class);
        $config->baseURL                   = 'https://example.com/';
        $config->forceGlobalSecureRequests = $force;
        Factories::injectMock('config', App::class, $config);
        $_SERVER['HTTPS'] = 'on';
    }

    public function testEveryHttpsResponseHasIt(): void
    {
        $this->https(true);

        // a page, and the redirect a before filter returns
        foreach (['login', 'import'] as $uri) {
            $result = $this->get($uri);
            $this->assertSame('max-age=' . Hsts::MAX_AGE, $result->response()->getHeaderLine('Strict-Transport-Security'), $uri);
        }
        $this->get('import')->assertRedirectTo('https://example.com/login');
    }

    public function testNotWithoutForcedHttps(): void
    {
        $this->https(false);

        $this->assertFalse($this->get('login')->response()->hasHeader('Strict-Transport-Security'));
    }

    public function testNotOverHttp(): void
    {
        $this->assertFalse($this->get('login')->response()->hasHeader('Strict-Transport-Security'));
    }
}
