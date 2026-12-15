<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Strict-Transport-Security on every HTTPS response: the browser will use only HTTPS for
 * this site for a year, even if a link or a typed address says http. CodeIgniter sends it
 * only on the redirect from http to https.
 *
 * Active only with app.forceGlobalSecureRequests = true, so local development over http is
 * not affected. Not includeSubDomains/preload: they would bind other sites of the domain.
 * A required filter, so it also runs on responses a before filter returns (login redirect).
 */
class Hsts implements FilterInterface
{
    public const MAX_AGE = 31_536_000;

    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        if (config('App')->forceGlobalSecureRequests && $request instanceof IncomingRequest && $request->isSecure()) {
            $response->setHeader('Strict-Transport-Security', 'max-age=' . self::MAX_AGE);
        }

        return $response;
    }
}
