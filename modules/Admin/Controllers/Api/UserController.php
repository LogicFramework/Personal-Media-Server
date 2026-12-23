<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use App\Support\Demo;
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
                'identity'  => service('profiles')->identity($user)->toIdentityArray(),
                'libraries' => array_map(
                    static fn (Library $library): array => ['id' => $library->id, 'name' => $library->name],
                    Services::accountAdministration()->librariesOf((int) $user->id),
                ),
                'devices' => array_map(
                    fn (Device $device): array => $this->describeDevice($device, $current),
                    // Named by strangers in the public demo: none is listed.
                    Demo::on() ? [] : service('devices')->forAccount((int) $user->id),
                ),
            ]);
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
