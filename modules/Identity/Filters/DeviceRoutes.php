<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use CodeIgniter\HTTP\IncomingRequest;

/**
 * The API routes an app uses before it has a token. They need no account and
 * no CSRF token, and ignore an Authorization header: an app that signs in
 * again may still send its old, revoked token.
 */
final class DeviceRoutes
{
    /** Method and path, without the leading slash. */
    private const ANONYMOUS = [
        ['POST', 'api/v1/devices'],
        ['POST', 'api/v1/devices/pair'],
        ['POST', 'api/v1/devices/pair/token'],
    ];

    public static function isAnonymous(IncomingRequest $request): bool
    {
        $method = strtoupper($request->getMethod());
        $path   = trim($request->getPath(), '/');

        return in_array([$method, $path], self::ANONYMOUS, true);
    }
}
