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
 * never accept a token.
 */
class DeviceToken implements FilterInterface
{
    private const SCHEME = 'Bearer ';

    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || ! Problem::isApiRequest($request)) {
            return null;
        }

        $header = $request->getHeaderLine('Authorization');

        if (
            strncasecmp($header, self::SCHEME, strlen(self::SCHEME)) !== 0
            || DeviceRoutes::isAnonymous($request)
            || trim($request->getPath(), '/') === 'api/v1/auth/login'
        ) {
            return null;
        }

        // Before the alias is set: authenticate() selects the default authenticator again.
        $signedIn = service('devices')->authenticate(trim(substr($header, strlen(self::SCHEME))));

        if ($signedIn === null) {
            return Problem::response(401, 'unauthenticated', lang('Identity.error.unauthenticated'));
        }

        [$account, $device] = $signedIn;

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
