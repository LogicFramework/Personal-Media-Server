<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use App\Controllers\ReadsInput;
use App\Support\Refusal;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The form on the account page (Identity) where an administrator states the address sign-in
 * codes are sent to. The address belongs to Access (Members); the password confirms it is them.
 */
class AccountEmailController extends BaseController
{
    use ReadsInput;

    private const ADDRESS = '/account';

    public function update(): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->inGroup('admin')) {
            return redirect()->to(self::ADDRESS)->with('error', lang('Identity.account.noPassword'));
        }

        try {
            // Throws on a wrong password, and counts the attempt like a sign-in does.
            service('signIn')->verifyCredentials((string) $user->username, $this->field('current_password'), $this->request->getIPAddress());
            service('members')->changeEmail((int) $user->id, (int) $user->id, $this->field('email'), $this->request->getIPAddress());
        } catch (Refusal $e) {
            return redirect()->to(self::ADDRESS)->with('error', $e->getMessage());
        }

        return redirect()->to(self::ADDRESS)->with('message', lang('Identity.account.emailSaved'));
    }
}
