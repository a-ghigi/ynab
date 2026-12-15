<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Every page needs a signed-in user, except the login and password reset pages.
 * Pages: redirect to the login, which then returns to the page asked. API: 401.
 * (Pages are not kept in the browser cache: CodeIgniter sends "Cache-Control: no-store"
 * by default, so "back" after logout shows nothing.)
 */
class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $auth     = service('auth');
        $response = service('response');

        if ($auth->user() !== null || $auth->loginFromRemember($request, $response)) {
            return null;
        }

        $path = $request instanceof IncomingRequest ? $request->getPath() : '';

        if (str_starts_with($path, 'api/') || $path === 'api') {
            return $response->setStatusCode(401)->setJSON(['error' => 'Accesso richiesto']);
        }

        if ($request->getMethod() === 'GET') {
            $query = $request->getUri()->getQuery();
            session()->set('auth_return_to', $path . ($query !== '' ? '?' . $query : ''));
        }

        // the after filters don't run on this response: copy the cookies here (session, the
        // deletion of an invalid "keep me signed in" cookie)
        return redirect()->to(site_url('login'))->withCookies();
    }

    /**
     * Runs on every page, login included.
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // A controller that returns redirect() sends a new response: the cookies set on the
        // shared one (new session id after login, renewed "keep me signed in") would be lost,
        // and the user signed out at the next page.
        $shared = service('response');
        if ($response !== $shared) {
            foreach ($shared->getCookies() as $cookie) {
                if (! $response->hasCookie($cookie->getName(), null, $cookie->getPrefix())) {
                    $response->setCookie($cookie);
                }
            }
        }

        return $response;
    }
}
