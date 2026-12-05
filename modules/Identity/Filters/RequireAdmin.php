<?php

declare(strict_types=1);

namespace Modules\Identity\Filters;

use App\Support\Problem;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Identity\Services\AccountService;

/**
 * Route filter "admin"; "admin:confirmed" is for destructive actions, which
 * also need a recently re-entered password.
 */
class RequireAdmin implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest) {
            return null;
        }

        $account = service('signIn')->currentUser();

        if ($account === null || ! $account->inGroup(AccountService::ROLE_ADMIN)) {
            return $this->refuse($request, 'forbidden', lang('Identity.error.forbidden'));
        }

        if (in_array('confirmed', $arguments ?? [], true) && ! service('signIn')->isPasswordRecentlyConfirmed()) {
            return $this->refuse($request, 'password_confirmation_required', lang('Identity.error.confirmationRequired'));
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }

    private function refuse(IncomingRequest $request, string $code, string $message): ResponseInterface
    {
        if (Problem::isApiRequest($request)) {
            return Problem::response(403, $code, $message);
        }

        return service('response', null, false)
            ->setStatusCode(403)
            ->setBody(view('Modules\Identity\Views\forbidden', ['title' => lang('Identity.forbidden.title'), 'message' => $message]));
    }
}
