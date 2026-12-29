<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use App\Controllers\ReadsInput;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Services\IdentityException;

/**
 * The first administrator, from the browser (ACC-02). Public, but only while the
 * installation has no account, and only with the setup code from the server.
 */
class SetupController extends BaseController
{
    use ReadsInput;

    public function show(): RedirectResponse|string
    {
        $setup = service('firstSetup');

        if (! $setup->isOpen()) {
            throw PageNotFoundException::forPageNotFound();
        }

        // Creates the code on first use; it is never shown on this page.
        $setup->code();

        return view('Modules\Identity\Views\setup\account', ['title' => lang('Identity.setup.title')]);
    }

    public function create(): RedirectResponse
    {
        $setup = service('firstSetup');

        if (! $setup->isOpen()) {
            throw PageNotFoundException::forPageNotFound();
        }

        $username = $this->field('username');

        try {
            $setup->complete(
                $this->field('code'),
                $username,
                $this->field('password'),
                $this->field('password_again'),
                $this->request->getIPAddress(),
                $this->field('email') === '' ? null : $this->field('email'),
            );
        } catch (IdentityException $e) {
            // Neither the code nor a password is repopulated.
            return redirect()->to('/setup')->with('error', $e->getMessage())->with('username', mb_substr($username, 0, 30));
        }

        // The assistant goes on from here (an address only: this module does not know who serves it).
        return redirect()->to('/welcome')->with('message', lang('Identity.setup.created'))->withCookies();
    }
}
