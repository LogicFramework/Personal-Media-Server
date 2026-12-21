<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Access\Services\DevSignIn;

/**
 * POST /login/dev/{admin|guest}: one-button sign-in on a development machine (DevSignIn). The
 * route exists only in development; outside it, or from any address but this machine's, the
 * answer is the same as for a page that does not exist.
 */
class DevLoginController extends BaseController
{
    public function signIn(string $who): RedirectResponse
    {
        $allowed = DevSignIn::allowed(ENVIRONMENT, $this->request->getHeaderLine('Host'), $this->request->getIPAddress());

        if (! $allowed || ! in_array($who, ['admin', 'guest'], true)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $signIn = service('signIn');

        if ($signIn->currentUser() !== null) {
            $signIn->signOut();
        }

        $user = $who === 'admin' ? service('devSignIn')->admin() : service('devSignIn')->guest();

        if ($user === null) {
            return redirect()->to('/login');
        }

        service('accessLogin')->complete($user, ['kind' => 'browser'], $this->request->getIPAddress());

        return redirect()->to('/')->withCookies();
    }
}
