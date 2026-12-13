<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The page a recovery address opens (see Services\Recovery). Opening it changes nothing; the
 * button signs the administrator in and spends the token.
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

        service('accessLogin')->complete($user, ['kind' => 'browser'], $this->request->getIPAddress());

        return redirect()->to('/admin/mail')->with('message', lang('Access.recovery.done'))->withCookies();
    }
}
