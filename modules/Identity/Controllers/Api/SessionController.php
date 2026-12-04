<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;

class SessionController extends ApiController
{
    public function signIn(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body   = $this->body();
            $signIn = service('signIn');

            if ($signIn->currentUser() !== null) {
                $signIn->signOut();
            }

            return $this->describe($signIn->signIn(
                $this->text($body, 'username'),
                $this->text($body, 'password'),
                $this->request->getIPAddress(),
            ));
        });
    }

    public function signOut(): ResponseInterface
    {
        service('signIn')->signOut();

        return $this->noContent();
    }

    public function confirm(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            service('signIn')->confirmPassword(
                $this->account(),
                $this->text($this->body(), 'password'),
                $this->request->getIPAddress(),
            );

            return $this->noContent();
        });
    }

    public function me(): ResponseInterface
    {
        return $this->describe($this->account());
    }

    private function describe(User $user): ResponseInterface
    {
        return $this->response->setJSON([
            'account' => [
                'id'       => (int) $user->id,
                'username' => $user->username,
                'role'     => $user->inGroup(AccountService::ROLE_ADMIN)
                    ? AccountService::ROLE_ADMIN
                    : AccountService::ROLE_MEMBER,
            ],
            'profile'    => service('activeProfile')->current($user)?->toPublicArray(),
            'csrf_token' => csrf_hash(),
        ]);
    }
}
