<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Access\Services\AccessException;

/**
 * Anonymous sign-in endpoints of contract revision 2 (docs/mobile-contract-v2.md §2, §3, §7).
 */
class LoginApiController extends AccessApiController
{
    /** GET /api/v1/invitations/{token}: looks, changes nothing. */
    public function invitation(string $token = ''): ResponseInterface
    {
        return $this->handle(function () use ($token): ResponseInterface {
            $row = service('invitations')->usable($token);

            if ($row === null) {
                throw AccessException::make('invitation_not_found', 404);
            }

            return $this->response->setJSON(['invitation' => service('invitations')->preview($row, service('instanceInfo')->serverName())]);
        });
    }

    public function start(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body = $this->body();
            service('captcha')->check($this->text($body, 'captcha_token'), $this->address());

            $answer = service('loginChallenges')->start(
                $this->text($body, 'email'),
                $this->text($body, 'purpose') ?: 'login',
                is_string($body['invitation_token'] ?? null) ? $body['invitation_token'] : null,
                $this->client($body),
                $this->address(),
                $this->locale(),
            );

            return $this->response->setStatusCode(202)->setJSON($answer);
        });
    }

    public function resend(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body = $this->body();
            service('captcha')->check($this->text($body, 'captcha_token'), $this->address());

            return $this->response->setStatusCode(202)->setJSON(
                service('loginChallenges')->resend($this->text($body, 'transaction_id'), $this->address(), $this->locale()),
            );
        });
    }

    public function verify(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body   = $this->body();
            $result = service('loginChallenges')->verify($this->text($body, 'transaction_id'), $this->text($body, 'code'));

            // The client named at the start wins; the body's is only for older flows.
            $client = $result['client']['kind'] === 'app' ? $result['client'] : $this->client($body) + $result['client'];

            return $this->response->setJSON(service('accessLogin')->complete($result['user'], $client, $this->address()));
        });
    }

    /** POST /api/v1/auth/password: administrators only. */
    public function password(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body = $this->body();
            service('captcha')->check($this->text($body, 'captcha_token'), $this->address());

            $login = service('accessLogin');
            $user  = $login->adminPassword($this->text($body, 'username'), $this->text($body, 'password'), $this->address());

            return $this->response->setJSON($login->complete($user, $this->client($body), $this->address()));
        });
    }

    /**
     * POST /api/v1/auth/two-factor: the second step of any sign-in answered with
     * `two_factor_required`. The answer is the one the first step would have given.
     */
    public function twoFactor(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body   = $this->body();
            $result = service('accessLogin')->completeTwoFactor($this->text($body, 'challenge_token'), $this->text($body, 'code'), $this->address());

            return $this->response->setStatusCode($result['client']['kind'] === 'device' ? 201 : 200)->setJSON($result['document']);
        });
    }

    public function refresh(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $token = $this->text($this->body(), 'refresh_token');

            if ($token === '' || strlen($token) > 200) {
                throw AccessException::make('invalid_refresh_token', 401);
            }

            return $this->response->setJSON(service('appCredentials')->refresh($token, $this->address()));
        });
    }
}
