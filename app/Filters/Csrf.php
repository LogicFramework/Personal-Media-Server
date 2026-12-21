<?php

declare(strict_types=1);

namespace App\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\CSRF as FrameworkCsrf;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Security\Exceptions\SecurityException;
use Modules\Identity\Filters\DeviceRoutes;

/**
 * CSRF protection that answers API requests with a problem document. A request
 * signed with a device token carries no cookie to forge, and the routes an app
 * uses to get a token carry none either. Three of those can answer a browser with a
 * session cookie: there a page of another site must not be able to send the request.
 */
class Csrf extends FrameworkCsrf
{
    /** Sign-in routes that open a cookie session for the client kind "browser". */
    private const OPENS_SESSION = ['api/v1/auth/code/verify', 'api/v1/auth/password', 'api/v1/auth/two-factor'];

    public function before(RequestInterface $request, $arguments = null)
    {
        if (
            service('clientContext')->device() !== null
            || ($request instanceof IncomingRequest && DeviceRoutes::isAnonymous($request) && ! $this->isCrossSiteCapable($request))
        ) {
            return null;
        }

        try {
            return parent::before($request, $arguments);
        } catch (SecurityException $e) {
            if ($request instanceof IncomingRequest && Problem::isApiRequest($request)) {
                return Problem::response(403, 'csrf_invalid', lang('App.error.csrf'));
            }

            throw $e;
        }
    }

    /**
     * Whether this is a sign-in that a form of another site could have posted: from a browser
     * (which names its origin) and without the JSON content type, which a browser only sends
     * across origins after a preflight that allows no cookies. Apps send neither header.
     */
    private function isCrossSiteCapable(IncomingRequest $request): bool
    {
        if (! in_array(trim($request->getPath(), '/'), self::OPENS_SESSION, true)) {
            return false;
        }

        $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));

        return $type !== 'application/json'
            && ($request->hasHeader('Origin') || $request->hasHeader('Sec-Fetch-Site'));
    }
}
