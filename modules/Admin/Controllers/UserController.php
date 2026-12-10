<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Playback\Config\Services as PlaybackServices;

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

    public function new(): string
    {
        return $this->page('user_new', 'users', lang('Admin.users.add'));
    }

    public function create(): RedirectResponse
    {
        $username = mb_substr($this->field('username'), 0, 30);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS . '/new', $refusal)->with('old_username', $username);
        }

        try {
            $user = service('accounts')->create($this->field('username'), $this->newPassword(), $this->field('role'), $this->actorId());
        } catch (IdentityException $e) {
            // Passwords never reach the session.
            return $this->failed(self::ADDRESS . '/new', $e->getMessage())->with('old_username', $username);
        }

        return $this->done(self::ADDRESS . '/' . $user->id, lang('Admin.users.created'));
    }

    public function show(int $id): string
    {
        $user = $this->find($id);

        return $this->page('user', 'users', (string) $user->username, [
            'user'      => $user,
            'isAdmin'   => $user->inGroup(AccountService::ROLE_ADMIN),
            'isSelf'    => $id === $this->actorId(),
            'profiles'  => service('profiles')->list($user),
            'avatars'   => config(Identity::class)->avatars,
            'libraries' => $this->librariesOf($id),
            'devices'   => service('devices')->forAccount($id),
        ]);
    }

    public function role(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            $role    = $this->field('role');
            $changed = service('accounts')->setRole($this->actorId(), $id, $role, $this->address());

            if ($changed && $role === AccountService::ROLE_MEMBER) {
                // A member keeps only libraries built from folders given to them.
                $disabled = service('libraryAccess')->disableUngranted(new Actor($this->actorId(), true), $id);

                if ($disabled > 0) {
                    return lang('Admin.users.roleSavedDisabled', [(string) $disabled]);
                }
            }

            return lang('Admin.users.roleSaved');
        });
    }

    public function password(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            service('accounts')->setPassword($this->actorId(), $id, $this->newPassword(), $this->address());
            PlaybackServices::grants()->revokeAccount($id, 'password_reset');

            return lang('Admin.users.passwordSaved');
        });
    }

    public function disable(int $id): RedirectResponse
    {
        return $this->change($id, function () use ($id): string {
            service('accounts')->disable($this->actorId(), $id, $this->address());
            PlaybackServices::grants()->revokeAccount($id, 'account_disabled');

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
            if ($this->librariesOf($id) !== []) {
                throw IdentityException::invalid(['account' => lang('Admin.users.ownsLibraries')]);
            }

            service('accounts')->delete($this->actorId(), $id, $this->address());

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

    public function createProfile(int $id): RedirectResponse
    {
        return $this->change($id, function (User $user): string {
            service('profiles')->createAsAdmin(
                $this->actorId(),
                $user,
                $this->field('name'),
                $this->field('avatar'),
                $this->request->getLocale(),
                $this->address(),
            );

            return lang('Admin.users.profileCreated');
        });
    }

    public function renameProfile(int $id, int $profileId): RedirectResponse
    {
        return $this->change($id, function (User $user) use ($profileId): string {
            service('profiles')->renameAsAdmin($this->actorId(), $user, $profileId, $this->field('name'), $this->address());

            return lang('Admin.users.profileRenamed');
        });
    }

    public function removePin(int $id, int $profileId): RedirectResponse
    {
        return $this->change($id, function (User $user) use ($profileId): string {
            service('profiles')->removePinAsAdmin($this->actorId(), $user, $profileId, $this->address());

            return lang('Admin.users.pinRemoved');
        });
    }

    public function deleteProfile(int $id, int $profileId): RedirectResponse
    {
        return $this->change($id, function (User $user) use ($profileId): string {
            service('profiles')->deleteAsAdmin($this->actorId(), $user, $profileId, $this->address());

            return lang('Admin.users.profileDeleted');
        });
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

    /**
     * @return list<Library>
     */
    private function librariesOf(int $userId): array
    {
        return array_values(array_filter(
            service('libraries')->all(),
            static fn (Library $library): bool => $library->ownerUserId === $userId,
        ));
    }
}
