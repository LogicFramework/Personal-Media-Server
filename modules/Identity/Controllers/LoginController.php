<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Filters\RequireAccount;
use Modules\Identity\Services\IdentityException;

class LoginController extends BaseController
{
    use ReadsInput;

    public function show(): RedirectResponse|string
    {
        if (service('signIn')->currentUser() !== null) {
            return redirect()->to('/profiles');
        }

        // A new installation has nobody to sign in: send the visitor to the setup.
        if (service('firstSetup')->isOpen()) {
            return redirect()->to('/setup');
        }

        return view('Modules\Identity\Views\login', ['title' => lang('Identity.login.title')]);
    }

    public function signIn(): RedirectResponse
    {
        if (service('signIn')->currentUser() !== null) {
            return redirect()->to('/profiles');
        }

        $username = $this->field('username');

        try {
            service('signIn')->signIn($username, $this->field('password'), $this->request->getIPAddress());
        } catch (IdentityException $e) {
            // Only the username is repopulated: a password must never reach the session.
            return redirect()->to('/login')
                ->with('error', $e->getMessage())
                ->with('username', mb_substr($username, 0, 30));
        }

        return redirect()->to($this->afterSignIn())->withCookies();
    }

    public function signOut(): RedirectResponse
    {
        service('signIn')->signOut();

        return redirect()->to('/login')->with('message', lang('Identity.login.signedOut'))->withCookies();
    }

    /** The /pair visit that was waiting for this sign-in, else the profiles. */
    private function afterSignIn(): string
    {
        $code = session(RequireAccount::PENDING_PAIR);

        if (! is_string($code)) {
            return '/profiles';
        }

        session()->remove(RequireAccount::PENDING_PAIR);

        return $code === '' ? '/pair' : '/pair?code=' . $code;
    }
}
