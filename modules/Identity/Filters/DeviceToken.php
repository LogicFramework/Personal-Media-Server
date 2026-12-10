<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;

/**
 * Global filter "device", the first one: an API request with a Bearer token is
 * judged by the token alone. It never falls back to the session cookie, and
 * keeps its state on the device row. Other Authorization schemes, such as
 * Basic from a reverse proxy, leave the cookie session as it is. HTML pages
 * never accept a token. A view device reaches only the routes of ViewScope.
 */
class DeviceToken implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || ! Problem::isApiRequest($request)) {
            return null;
        }

        // Any Bearer scheme is a token request, even with an empty or malformed
        // token: it must never fall back to the cookie session.
        if (
            preg_match('/\ABearer(?:[ \t]+(.*))?\z/is', $request->getHeaderLine('Authorization'), $matches) !== 1
            || DeviceRoutes::isAnonymous($request)
            || trim($request->getPath(), '/') === 'api/v1/auth/login'
        ) {
            return null;
        }

        $token = trim($matches[1] ?? '');

        // Before the alias is set: authenticate() selects the default authenticator again.
        $signedIn = $token === '' ? null : service('devices')->authenticate($token);

        if ($signedIn === null) {
            return Problem::response(401, 'unauthenticated', lang('Identity.error.unauthenticated'));
        }

        [$account, $device] = $signedIn;

        // The path and method the router matched, so no other spelling passes.
        if ($device->isView() && ! ViewScope::allows($request->getMethod(), trim($request->getPath(), '/'))) {
            return Problem::response(403, 'forbidden', lang('Identity.error.viewOnly'));
        }

        service('clientContext')->useDevice($device);

        /** @var AccessTokens $tokens */
        $tokens = auth()->setAuthenticator('tokens')->getAuthenticator();
        $tokens->login($account);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
