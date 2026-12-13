<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * Where someone signed in approves or refuses an app that started a browser-assisted sign-in
 * (docs/mobile-contract-v2.md §6). The page shows the name and platform the app gave and the server;
 * the app gets its credentials only by polling with its PKCE verifier. No redirect carries the code.
 */
class AppSigninController extends BaseController
{
    public function show(): string
    {
        $code = $this->request->getGet('code');
        $code = is_string($code) && mb_check_encoding($code, 'UTF-8') ? $code : '';
        $app  = $code === '' ? null : service('nativeAuth')->find($code);

        return view('Modules\Access\Views\app_signin', [
            'title'  => lang('Access.native.title'),
            'code'   => $code,
            'app'    => $app,
            'server' => service('instanceInfo')->serverName(),
        ]);
    }

    public function decide(): RedirectResponse
    {
        $action = (string) $this->request->getPost('action');
        $code   = (string) $this->request->getPost('code');

        if ($action !== 'approve' && $action !== 'deny') {
            return redirect()->to('/app-signin');
        }

        $done = service('nativeAuth')->decide(auth()->user(), $code, $action === 'approve');

        return redirect()->to('/app-signin')->with(
            $done ? 'message' : 'error',
            lang($done ? ($action === 'approve' ? 'Access.native.approved' : 'Access.native.denied') : 'Access.native.unknown'),
        );
    }
}
