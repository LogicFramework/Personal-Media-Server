<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Global filter: refuses anonymous and expired sessions. The routes an app uses
 * to get a token are open (DeviceRoutes).
 */
class RequireAccount implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (
            ! $request instanceof IncomingRequest
            || DeviceRoutes::isAnonymous($request)
            || service('signIn')->currentUser() !== null
        ) {
            return null;
        }

        if (Problem::isApiRequest($request)) {
            return Problem::response(401, 'unauthenticated', lang('Identity.error.unauthenticated'));
        }

        return redirect()->to('/login');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
