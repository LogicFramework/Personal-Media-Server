<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The page an invitation link opens. It only shows what is offered: visiting uses nothing up and
 * signs nobody in. The person gives an email address, proves it with a code, and that one step accepts
 * the invitation and signs in.
 */
class InviteController extends LoginController
{
    public function show(string $token = ''): string
    {
        $invitations = service('invitations');
        $row         = $invitations->usable($token);

        if ($row === null) {
            $this->response->setStatusCode(404);

            return $this->page('Modules\Access\Views\invite_invalid', lang('Access.invite.invalidTitle'));
        }

        return $this->page('Modules\Access\Views\invite', lang('Access.invite.pageTitle', [service('instanceInfo')->serverName()]), [
            'preview' => $invitations->preview($row, service('instanceInfo')->serverName()),
            'token'   => $token,
            'email'   => (string) session('email'),
        ]);
    }

    public function start(string $token = ''): RedirectResponse
    {
        if (service('invitations')->usable($token) === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->begin('invitation', $token, '/invite/' . $token, '/login/code');
    }
}
