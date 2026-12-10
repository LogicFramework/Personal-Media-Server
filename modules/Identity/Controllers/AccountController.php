<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Services\IdentityException;

/**
 * What a signed-in account changes about itself. The global filter guarantees
 * the account; no profile is needed.
 */
class AccountController extends BaseController
{
    use ReadsInput;

    public function show(): string
    {
        return view('Modules\Identity\Views\account', [
            'title'   => lang('Identity.account.title'),
            'devices' => service('devices')->forAccount((int) auth()->user()->id),
        ]);
    }

    public function password(): RedirectResponse
    {
        // Passwords are never repopulated: they must not reach the session.
        try {
            if ($this->field('new_password') !== $this->field('new_password_again')) {
                throw IdentityException::invalid(['password' => lang('Identity.cli.mismatch')]);
            }

            service('accounts')->changeOwnPassword(
                (int) auth()->user()->id,
                $this->field('current_password'),
                $this->field('new_password'),
                $this->request->getIPAddress(),
            );
        } catch (IdentityException $e) {
            return redirect()->to('/account')->with('error', $e->getMessage());
        }

        session()->regenerate(true);

        return redirect()->to('/account')->with('message', lang('Identity.account.passwordChanged'))->withCookies();
    }
}
