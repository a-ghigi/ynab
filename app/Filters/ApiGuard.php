<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The JSON API is excluded from the CSRF filter. To stop cross-site form posts,
 * every state-changing API call must carry a custom header, which browsers never
 * send cross-origin without a CORS preflight (which we don't allow).
 */
class ApiGuard implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return null;
        }

        if ($request->getHeaderLine('X-Requested-With') !== 'XMLHttpRequest') {
            return service('response')
                ->setStatusCode(403)
                ->setJSON(['error' => 'Header X-Requested-With: XMLHttpRequest richiesto']);
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
