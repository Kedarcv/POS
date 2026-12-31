<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Session;

/**
 * Stops one address from flooding the system. A whole shop can share one
 * address, so people at work get far more room than a stranger does.
 */
class RateLimit implements FilterInterface
{
    /**
     * Requests a minute from one address.
     */
    public const STRANGERS = 120;

    public const WORKING = 1200;

    public function before(RequestInterface $request, $arguments = null)
    {
        $path    = trim($request->getUri()->getPath(), '/');
        $system  = preg_match('#^(index\.php/)?(api/sync|webhook)/#', $path) === 1;
        $working = $system || ($_COOKIE[config(Session::class)->cookieName] ?? '') !== '';
        $limit   = $working ? self::WORKING : self::STRANGERS;
        if (service('throttler')->check('all-' . ($working ? 'w' : 's') . md5($request->getIPAddress()), $limit, MINUTE)) {
            return null;
        }

        return service('response')->setStatusCode(ResponseInterface::HTTP_TOO_MANY_REQUESTS)
            ->setHeader('Retry-After', '10')
            ->setContentType('text/plain')
            ->setBody('Too many requests. Wait a few seconds and try again.');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
