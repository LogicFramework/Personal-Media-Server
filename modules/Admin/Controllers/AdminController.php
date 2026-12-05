<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Controllers\ConfirmsPassword;
use Modules\Identity\Controllers\ReadsInput;

/**
 * What the administration pages share. The routes require an administrator;
 * every change is recorded in the audit log, by the service that makes it or
 * by the controller.
 */
abstract class AdminController extends BaseController
{
    use ConfirmsPassword;
    use ReadsInput {
        field as protected;
    }

    protected function account(): User
    {
        // The route filter guarantees a signed-in administrator.
        return auth()->user();
    }

    protected function actorId(): int
    {
        return (int) $this->account()->id;
    }

    protected function address(): string
    {
        return $this->request->getIPAddress();
    }

    /**
     * @param string               $name    view below Views/
     * @param string               $section entry of the administration navigation
     * @param array<string, mixed> $data
     */
    protected function page(string $name, string $section, string $title, array $data = []): string
    {
        return view('Modules\Admin\Views\\' . $name, $data + [
            'title'         => $title,
            'section'       => $section,
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
        ]);
    }

    protected function failed(string $to, string $message): RedirectResponse
    {
        // A refused request may still have confirmed the password.
        return redirect()->to($to)->with('error', $message)->withCookies();
    }

    protected function done(string $to, string $message): RedirectResponse
    {
        // After a password confirmation the session cookie is new.
        return redirect()->to($to)->with('message', $message)->withCookies();
    }
}
