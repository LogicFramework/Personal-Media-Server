<?php

declare(strict_types=1);

namespace Modules\Library\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Controllers\ReadsInput;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;

/**
 * What the library pages share: who is asking, how a refusal is shown, and the
 * password asked again before destructive actions and changes of access.
 */
abstract class WebController extends BaseController
{
    use ReadsInput {
        field as protected;
    }

    protected function actor(): Actor
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    /**
     * @return string|null why the action may not go on; null when the password
     *                     was entered recently or is entered correctly now
     */
    protected function unconfirmed(): ?string
    {
        $signIn = service('signIn');

        if ($signIn->isPasswordRecentlyConfirmed()) {
            return null;
        }

        if ($this->field('password') === '') {
            return lang('Identity.error.confirmationRequired');
        }

        try {
            $signIn->confirmPassword(auth()->user(), $this->field('password'), $this->request->getIPAddress());
        } catch (IdentityException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * A page for something the account may not see or change.
     *
     * @throws PageNotFoundException for what does not exist, or may not be known to exist
     */
    protected function refused(LibraryException $e): ResponseInterface
    {
        if (str_starts_with($e->errorCode, 'unknown')) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }

        return $this->response
            ->setStatusCode(403)
            ->setBody(view('Modules\Identity\Views\forbidden', ['title' => lang('Identity.forbidden.title'), 'message' => $e->getMessage()]));
    }

    protected function failed(string $to, string $message): RedirectResponse
    {
        return redirect()->to($to)->with('error', $message);
    }

    protected function done(string $to, string $message): RedirectResponse
    {
        // After a password confirmation the session cookie is new.
        return redirect()->to($to)->with('message', $message)->withCookies();
    }

    /**
     * @return array{root: string, path: string} the folder named in the address
     */
    protected function folderQuery(): array
    {
        $root = $this->request->getGet('root');
        $path = $this->request->getGet('path');

        return ['root' => is_string($root) ? $root : '', 'path' => is_string($path) ? $path : ''];
    }
}
