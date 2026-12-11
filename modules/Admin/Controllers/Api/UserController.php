<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Admin\Config\Services;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Controllers\Api\ManagementController;
use Modules\Library\Services\Library;

/**
 * Accounts with their profiles and devices (ADM-01), as the administration
 * pages manage them. Every change needs a recently confirmed password.
 */
class UserController extends ManagementController
{
    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->paging();
        $accounts         = service('accounts')->all();

        $data = array_map(static fn (array $account): array => [
            'id'       => $account['id'],
            'username' => $account['username'],
            'role'     => $account['isAdmin'] ? 'admin' : 'member',
            'disabled' => $account['isDisabled'],
        ], array_slice($accounts, ($page - 1) * $perPage, $perPage));

        return $this->paged($data, $page, $perPage, count($accounts));
    }

    public function show(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $user    = $this->find($id);
            $current = service('clientContext')->device()?->id;

            return $this->response->setJSON($this->describe($user) + [
                'is_self'   => (int) $user->id === (int) $this->account()->id,
                'profiles'  => array_map(static fn ($profile): array => $profile->toPublicArray(), service('profiles')->list($user)),
                'libraries' => array_map(
                    static fn (Library $library): array => ['id' => $library->id, 'name' => $library->name],
                    Services::accountAdministration()->librariesOf((int) $user->id),
                ),
                'devices' => array_map(
                    fn (Device $device): array => $this->describeDevice($device, $current),
                    service('devices')->forAccount((int) $user->id),
                ),
            ]);
        });
    }

    public function create(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            $body = $this->body();
            $user = service('accounts')->create(
                $this->text($body, 'username'),
                $this->text($body, 'password'),
                $this->text($body, 'role'),
                (int) $this->account()->id,
            );

            return $this->response->setStatusCode(201)->setJSON($this->describe($user));
        });
    }

    public function role(string $id): ResponseInterface
    {
        return $this->change($id, fn (User $user): ResponseInterface => $this->response->setJSON([
            'disabled_libraries' => Services::accountAdministration()->setRole(
                (int) $this->account()->id,
                (int) $user->id,
                $this->text($this->body(), 'role'),
                $this->request->getIPAddress(),
            ),
        ]));
    }

    public function password(string $id): ResponseInterface
    {
        return $this->change($id, function (User $user): ResponseInterface {
            // It would end the app's own token; one's own password is changed on the web.
            if ((int) $user->id === (int) $this->account()->id) {
                throw IdentityException::ownAccount();
            }

            Services::accountAdministration()->setPassword(
                (int) $this->account()->id,
                (int) $user->id,
                $this->text($this->body(), 'password'),
                $this->request->getIPAddress(),
            );

            return $this->noContent();
        });
    }

    public function disable(string $id): ResponseInterface
    {
        return $this->change($id, function (User $user): ResponseInterface {
            Services::accountAdministration()->disable((int) $this->account()->id, (int) $user->id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function enable(string $id): ResponseInterface
    {
        return $this->change($id, function (User $user): ResponseInterface {
            service('accounts')->enable((int) $this->account()->id, (int) $user->id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function delete(string $id): ResponseInterface
    {
        return $this->change($id, function (User $user): ResponseInterface {
            // Said before the libraries one owns, which the web page names first.
            if ((int) $user->id === (int) $this->account()->id) {
                throw IdentityException::ownAccount();
            }

            Services::accountAdministration()->delete((int) $this->account()->id, (int) $user->id, $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function removeDevice(string $id, string $deviceId): ResponseInterface
    {
        return $this->change($id, function (User $user) use ($deviceId): ResponseInterface {
            $removed = service('devices')->revoke(
                (int) $user->id,
                $this->id($deviceId),
                $this->request->getIPAddress(),
                (int) $this->account()->id,
            );

            if (! $removed) {
                throw IdentityException::deviceNotFound();
            }

            return $this->noContent();
        });
    }

    public function createProfile(string $id): ResponseInterface
    {
        return $this->change($id, function (User $user): ResponseInterface {
            $body    = $this->body();
            $profile = service('profiles')->createAsAdmin(
                (int) $this->account()->id,
                $user,
                $this->text($body, 'name'),
                $this->text($body, 'avatar'),
                $this->request->getLocale(),
                $this->request->getIPAddress(),
            );

            return $this->response->setStatusCode(201)->setJSON($profile->toPublicArray());
        });
    }

    public function renameProfile(string $id, string $profileId): ResponseInterface
    {
        return $this->change($id, function (User $user) use ($profileId): ResponseInterface {
            $profiles = service('profiles');
            $profile  = $this->id($profileId);
            $profiles->renameAsAdmin(
                (int) $this->account()->id,
                $user,
                $profile,
                $this->text($this->body(), 'name'),
                $this->request->getIPAddress(),
            );

            return $this->response->setJSON($profiles->get($user, $profile)->toPublicArray());
        });
    }

    public function removePin(string $id, string $profileId): ResponseInterface
    {
        return $this->change($id, function (User $user) use ($profileId): ResponseInterface {
            service('profiles')->removePinAsAdmin((int) $this->account()->id, $user, $this->id($profileId), $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    public function deleteProfile(string $id, string $profileId): ResponseInterface
    {
        return $this->change($id, function (User $user) use ($profileId): ResponseInterface {
            service('profiles')->deleteAsAdmin((int) $this->account()->id, $user, $this->id($profileId), $this->request->getIPAddress());

            return $this->noContent();
        });
    }

    /**
     * Runs a change of an account that exists, once the password has been
     * confirmed.
     *
     * @param Closure(User): ResponseInterface $action
     */
    private function change(string $id, Closure $action): ResponseInterface
    {
        return $this->handle(function () use ($id, $action): ResponseInterface {
            $user = $this->find($id);
            $this->confirmed();

            return $action($user);
        });
    }

    /**
     * @throws IdentityException
     */
    private function find(string $id): User
    {
        return service('accounts')->get($this->id($id));
    }

    /**
     * @return array{id: int, username: string, role: string, disabled: bool}
     */
    private function describe(User $user): array
    {
        return $this->describeAccount($user) + ['disabled' => $user->isBanned()];
    }
}
