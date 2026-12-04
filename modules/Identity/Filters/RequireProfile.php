<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Route filter "profile": a profile must be selected and still unlocked.
 */
class RequireProfile implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $account = service('signIn')->currentUser();

        if ($account === null) {
            return redirect()->to('/login');
        }

        $active = service('activeProfile');

        if ($active->current($account) !== null || $active->restoreRemembered($account) !== null) {
            return null;
        }

        if (Problem::isApiRequest($request)) {
            return Problem::response(403, 'profile_required', lang('Identity.error.profileRequired'));
        }

        return redirect()->to('/profiles');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
