<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Access\Services\AccessException;

/**
 * What a signed-in account sees of itself: identity, permissions and sessions (contract §4, §5, §7).
 */
class SelfApiController extends AccessApiController
{
    public function updateMe(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $user = $this->account();
            service('profiles')->update($user, $this->body());

            return $this->response->setJSON($this->me($user));
        });
    }

    public function permissions(): ResponseInterface
    {
        return $this->handle(fn (): ResponseInterface => $this->response->setJSON(service('permissions')->describe((int) $this->account()->id)));
    }

    public function sessions(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            [$web, $device] = $this->current();

            return $this->response->setJSON(['data' => service('sessionRegistry')->list((int) $this->account()->id, $web, $device)]);
        });
    }

    public function revoke(string $id = ''): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            if (! service('sessionRegistry')->revoke((int) $this->account()->id, $id, $this->address())) {
                throw AccessException::make('not_found', 404);
            }

            return $this->response->setStatusCode(204);
        });
    }

    public function revokeOthers(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            [$web, $device] = $this->current();
            $n              = service('sessionRegistry')->revokeOthers((int) $this->account()->id, $web, $device, $this->address());

            return $this->response->setJSON(['revoked' => $n]);
        });
    }

    /** @return array<string, mixed> */
    private function me(\CodeIgniter\Shield\Entities\User $user): array
    {
        $login = service('accessLogin');
        $doc   = ['account' => $login->account($user), 'identity' => service('activeProfile')->current($user)->toIdentityArray()];
        $dev   = service('clientContext')->device();

        if ($dev === null) {
            $doc['csrf_token'] = csrf_hash();
        } else {
            $doc['device'] = ['id' => $dev->id, 'name' => $dev->name, 'platform' => $dev->platform, 'scope' => $dev->scope];
        }

        return $doc;
    }

    /** @return array{0: ?int, 1: ?int} the register id of this browser session, or the id of this device */
    private function current(): array
    {
        $device = service('clientContext')->device();

        return $device === null
            ? [service('signIn')->currentWebSessionId() ?: null, null]
            : [null, $device->id];
    }
}
