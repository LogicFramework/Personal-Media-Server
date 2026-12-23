<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use App\Controllers\ReadsInput;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Services\IdentityException;

/**
 * Where someone signed in types the code a television shows, and approves or
 * refuses it. The global filter guarantees the account; no profile is needed.
 * No redirect from here carries the code.
 */
class PairController extends BaseController
{
    use ReadsInput;

    public function show(): string
    {
        $code    = $this->request->getGet('code');
        // The view cannot print bytes that are not text.
        $code    = is_string($code) && mb_check_encoding($code, 'UTF-8') ? $code : '';
        $pairing = null;
        $problem = null;

        if ($code !== '') {
            try {
                $pairing = service('pairing')->find($code, $this->request->getIPAddress());
                $problem = $pairing === null ? lang('Identity.pair.unknown') : null;
            } catch (IdentityException $e) {
                $problem = $e->getMessage();
            }
        }

        return view('Modules\Identity\Views\pair', [
            'title'   => lang('Identity.pair.title'),
            'code'    => $code,
            'pairing' => $pairing,
            'problem' => $problem,
        ]);
    }

    public function decide(): RedirectResponse
    {
        $action = $this->field('action');

        if ($action !== 'approve' && $action !== 'deny') {
            return redirect()->to('/pair');
        }

        try {
            $decided = service('pairing')->decide(
                auth()->user(),
                $this->field('code'),
                $action === 'approve',
                $this->request->getIPAddress(),
            );
        } catch (IdentityException $e) {
            return redirect()->to('/pair')->with('error', $e->getMessage());
        }

        if (! $decided) {
            return redirect()->to('/pair')->with('error', lang('Identity.pair.unknown'));
        }

        return redirect()->to('/pair')->with('message', lang($action === 'approve' ? 'Identity.pair.approved' : 'Identity.pair.denied'));
    }
}
