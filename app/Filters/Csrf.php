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
 * uses to get a token start no session; neither needs a CSRF token.
 */
class Csrf extends FrameworkCsrf
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (
            service('clientContext')->device() !== null
            || ($request instanceof IncomingRequest && DeviceRoutes::isAnonymous($request))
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
}
