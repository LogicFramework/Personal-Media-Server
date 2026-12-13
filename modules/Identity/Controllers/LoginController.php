<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;

/** Signing out. Signing in is in the Access module (email codes; an administrator's password). */
class LoginController extends BaseController
{
    public function signOut(): RedirectResponse
    {
        service('signIn')->signOut();

        return redirect()->to('/login')->with('message', lang('Identity.login.signedOut'))->withCookies();
    }
}
