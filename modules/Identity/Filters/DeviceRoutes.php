<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use CodeIgniter\HTTP\IncomingRequest;

/**
 * The API routes an app uses before it has a token: signing in, the server
 * check, and the CORS preflight a browser sends without credentials. They need
 * no account and no CSRF token, and ignore an Authorization header: an app that
 * signs in again may still send its old, revoked token.
 */
final class DeviceRoutes
{
    /** Method and path, without the leading slash. */
    private const ANONYMOUS = [
        ['GET', 'api/v1/server'],
        ['POST', 'api/v1/devices'],
        ['POST', 'api/v1/devices/pair'],
        ['POST', 'api/v1/devices/pair/token'],
        // Contract revision 2: sign-in by invitation, email code, administrator password or browser approval.
        ['POST', 'api/v1/auth/code/start'],
        ['POST', 'api/v1/auth/code/resend'],
        ['POST', 'api/v1/auth/code/verify'],
        ['POST', 'api/v1/auth/password'],
        ['POST', 'api/v1/auth/two-factor'],
        ['POST', 'api/v1/auth/refresh'],
        ['POST', 'api/v1/auth/native/start'],
        ['POST', 'api/v1/auth/native/token'],
        // Sonarr, Radarr or a script with the integration key, which the controller checks (ADM-08).
        ['POST', 'api/v1/integrations/scan'],
    ];

    public static function isAnonymous(IncomingRequest $request): bool
    {
        $method = strtoupper($request->getMethod());
        $path   = trim($request->getPath(), '/');

        if ($method === 'OPTIONS') {
            return str_starts_with($path, 'api/');
        }

        // An invitation is looked at before anyone is signed in; the token is the whole address.
        if ($method === 'GET' && preg_match('#\Aapi/v1/invitations/[A-Za-z0-9_-]{1,100}\z#', $path) === 1) {
            return true;
        }

        return in_array([$method, $path], self::ANONYMOUS, true);
    }
}
