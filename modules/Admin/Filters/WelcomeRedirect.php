<?php

declare(strict_types=1);

namespace Modules\Admin\Filters;

use App\Support\Demo;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Admin\Config\Services;
use Modules\Identity\Services\AccountService;

/**
 * Route filter "welcome", on the start page only: an administrator is taken to the
 * assistant until it was finished or put off. Every other page stays reachable.
 */
class WelcomeRedirect implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $request instanceof IncomingRequest || $request->getMethod() !== 'GET' || Demo::on()) {
            return null;
        }

        $account = service('signIn')->currentUser();

        if ($account === null || ! $account->inGroup(AccountService::ROLE_ADMIN) || ! Services::setupChecklist()->isOpen()) {
            return null;
        }

        return redirect()->to('/welcome');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
