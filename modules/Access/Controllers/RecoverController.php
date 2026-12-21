<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Access\Services\AccessException;

/**
 * The page a recovery address opens (see Services\Recovery). Opening it changes nothing; the
 * button signs the administrator in and spends the token. It replaces mail and the CAPTCHA, not the
 * second factor: an administrator with two-factor sign-in still types a code (or, without the
 * phone, the operator runs pms:2fa:disable first).
 */
class RecoverController extends BaseController
{
    public function show(string $token = ''): string
    {
        if (! service('recovery')->isValid($token)) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Access\Views\recover', ['title' => lang('Access.recovery.title'), 'token' => $token]);
    }

    public function redeem(string $token = ''): RedirectResponse
    {
        $user = service('recovery')->redeem($token);

        if ($user === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            service('accessLogin')->complete($user, ['kind' => 'browser'], $this->request->getIPAddress());
        } catch (AccessException $e) {
            if ($e->errorCode !== 'two_factor_required') {
                throw $e;
            }

            session()->set(LoginController::TWO_FACTOR, (string) $e->extra['challenge_token']);

            return redirect()->to('/login/two-factor');
        }

        return redirect()->to('/admin/mail')->with('message', lang('Access.recovery.done'))->withCookies();
    }
}
