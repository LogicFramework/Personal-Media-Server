<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;

class SessionController extends ApiController
{
    /**
     * Revision 1 route, kept for administrators: a browser session from a password. Members have
     * no password; they use /api/v1/auth/code/*.
     */
    public function signIn(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body    = $this->body();
            $address = $this->request->getIPAddress();

            if (service('signIn')->currentUser() !== null) {
                service('signIn')->signOut();
            }

            service('captcha')->check($this->text($body, 'captcha_token'), $address);
            $login = service('accessLogin');
            $user  = $login->adminPassword($this->text($body, 'username'), $this->text($body, 'password'), $address);

            return $this->response->setJSON($login->complete($user, ['kind' => 'browser'], $address));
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
        $description = [
            'account'  => service('accessLogin')->account($user),
            'identity' => service('activeProfile')->current($user)->toIdentityArray(),
        ];
        $device = service('clientContext')->device();

        // A device sends its token instead of a CSRF token, and must not open a session.
        if ($device === null) {
            $description['csrf_token'] = csrf_hash();
        } else {
            $description['device'] = $this->summary($device);
        }

        return $this->response->setJSON($description);
    }
}
