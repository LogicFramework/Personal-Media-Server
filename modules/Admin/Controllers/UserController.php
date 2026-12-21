<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Modules\Admin\Config\Services;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;

/**
 * Accounts and their profiles (ADM-01). Every change needs a recently entered
 * password (docs/SECURITY.md).
 */
class UserController extends AdminController
{
    private const ADDRESS = '/admin/users';

    public function index(): string
    {
        return $this->page('users', 'users', lang('Admin.users.title'), [
            'accounts' => service('accounts')->all(),
        ]);
    }

    public function show(int $id): string
    {
        $user = $this->find($id);

        return $this->page('user', 'users', (string) $user->username, [
            'user'      => $user,
            'isAdmin'   => $user->inGroup(AccountService::ROLE_ADMIN),
            'isSelf'    => $id === $this->actorId(),
            'identity'  => service('profiles')->identity($user),
            'access'    => service('members')->byUser($id),
            'grants'    => service('accessGrants')->all($id),
            'sessions'  => (new \Modules\Identity\Services\WebSessions(db_connect()))->forAccount($id),
            'libraries' => Services::accountAdministration()->librariesOf($id),
            'devices'   => service('devices')->forAccount($id),
            'twoFactor' => service('twoFactor')->isEnabled($id),
        ]);
    }

    public function role(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            $disabled = Services::accountAdministration()->setRole($this->actorId(), $id, $this->field('role'), $this->address());

            return $disabled > 0
                ? lang('Admin.users.roleSavedDisabled', [(string) $disabled])
                : lang('Admin.users.roleSaved');
        });
    }

    public function password(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            Services::accountAdministration()->setPassword($this->actorId(), $id, $this->newPassword(), $this->address());

            return lang('Admin.users.passwordSaved');
        });
    }

    public function disable(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            Services::accountAdministration()->disable($this->actorId(), $id, $this->address());

            return lang('Admin.users.wasDisabled');
        });
    }

    public function enable(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            service('accounts')->enable($this->actorId(), $id, $this->address());

            return lang('Admin.users.wasEnabled');
        });
    }

    public function delete(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            Services::accountAdministration()->delete($this->actorId(), $id, $this->address());

            return lang('Admin.users.deleted');
        }, self::ADDRESS);
    }

    public function removeDevice(int $id, int $deviceId): RedirectResponse
    {
        return $this->change($id, function () use ($id, $deviceId): string {
            if (! service('devices')->revoke($id, $deviceId, $this->address(), $this->actorId())) {
                throw IdentityException::deviceNotFound();
            }

            return lang('Identity.devices.removed');
        });
    }

    /**
     * Turns another account's two-factor sign-in off, for someone who lost the phone and the
     * recovery codes (ACC-03). Always asks for the acting administrator's password, also where
     * identity.askPasswordAgain is off: it weakens how that account signs in. Audited.
     */
    public function disableTwoFactor(int $id): RedirectResponse
    {
        $user = $this->find($id);
        $page = self::ADDRESS . '/' . $id;

        if ($id === $this->actorId()) {
            return $this->failed($page, lang('Admin.users.twoFactorOwn'));
        }

        try {
            if ($this->field('password') === '') {
                throw IdentityException::invalidPassword();
            }

            service('signIn')->verifyPassword($this->account(), $this->field('password'), $this->address());
        } catch (IdentityException $e) {
            return $this->failed($page, $e->getMessage());
        }

        service('twoFactor')->disable((int) $user->id, $this->actorId(), 'admin', $this->address());

        return $this->done($page, lang('Admin.users.twoFactorDisabled'));
    }

    /**
     * Runs a change of an account once the password has been confirmed.
     *
     * @param Closure(User): string $action returns the message to show
     * @param string|null           $after  where to go on success; the account's page by default
     */
    private function change(int $id, Closure $action, ?string $after = null): RedirectResponse
    {
        $user = $this->find($id);
        $page = self::ADDRESS . '/' . $id;

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($page, $refusal);
        }

        try {
            $message = $action($user);
        } catch (IdentityException $e) {
            if ($e->errorCode === 'not_found') {
                throw PageNotFoundException::forPageNotFound($e->getMessage());
            }

            return $this->failed($page, $e->getMessage());
        }

        return $this->done($after ?? $page, $message);
    }

    /**
     * The new password, typed twice.
     *
     * @throws IdentityException
     */
    private function newPassword(): string
    {
        if ($this->field('new_password') !== $this->field('new_password_again')) {
            throw IdentityException::invalid(['password' => lang('Identity.cli.mismatch')]);
        }

        return $this->field('new_password');
    }

    private function find(int $id): User
    {
        try {
            return service('accounts')->get($id);
        } catch (IdentityException $e) {
            throw PageNotFoundException::forPageNotFound($e->getMessage());
        }
    }
}
