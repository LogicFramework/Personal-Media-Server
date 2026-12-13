<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Services\PairingService;

/**
 * Global filter: refuses anonymous and expired sessions. The routes an app uses
 * to get a token are open (DeviceRoutes).
 */
class RequireAccount implements FilterInterface
{
    /**
     * Session key: a visit of /pair waits for the sign-in. Holds the code it
     * came with, or "" without a well-formed one. No other page is remembered.
     */
    public const PENDING_PAIR = 'pms_pending_pair';

    /** Same for /app-signin: the approval of an app that started a browser-assisted sign-in. */
    public const PENDING_APP = 'pms_pending_app';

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

        if (strtoupper($request->getMethod()) === 'GET' && trim($request->getPath(), '/') === 'pair') {
            $code = $request->getGet('code');
            session()->set(self::PENDING_PAIR, is_string($code) ? PairingService::asShown($code) ?? '' : '');
        }

        if (strtoupper($request->getMethod()) === 'GET' && trim($request->getPath(), '/') === 'app-signin') {
            $code = $request->getGet('code');
            session()->set(self::PENDING_APP, is_string($code) ? PairingService::asShown($code) ?? '' : '');
        }

        return redirect()->to('/login');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
