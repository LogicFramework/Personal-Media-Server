<?php

declare(strict_types=1);

namespace App\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Required after filter: lets web apps of another origin (webOS, Tizen) use the
 * API and read the signed pictures (/artwork). No credentials are allowed, so a browser sends no cookie and shows no
 * answer to a request that had one; such an app signs in with a token. As a
 * required filter it also covers the refusals of the filters before it.
 * /stream sends its own headers (StreamController, and Nginx for the files).
 */
class ApiCors implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        if (
            ! $request instanceof IncomingRequest
            || ! (Problem::isApiRequest($request) || str_starts_with(trim($request->getPath(), '/'), 'artwork/'))
        ) {
            return null;
        }

        self::allow($response);

        if (strtoupper($request->getMethod()) === 'OPTIONS') {
            $response
                ->setHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept-Language')
                ->setHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
        }

        return null;
    }

    /** The headers of every answer; also used by App\Debug\ApiExceptionHandler, which runs after no filter. */
    public static function allow(ResponseInterface $response): ResponseInterface
    {
        // Without it a script of another origin cannot read how long to wait after a 429.
        return $response
            ->setHeader('Access-Control-Allow-Origin', '*')
            ->setHeader('Access-Control-Expose-Headers', 'Retry-After');
    }
}
