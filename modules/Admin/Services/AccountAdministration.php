<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryAccess;
use Modules\Library\Services\LibraryService;
use Modules\Playback\Services\Grants\GrantService;
use SensitiveParameter;

/**
 * Changes of an account that reach beyond the account itself, to its libraries
 * and playback sessions; the pages and the API both make them here. Callers
 * check that the one acting is an administrator with a confirmed password.
 */
class AccountAdministration
{
    public function __construct(
        private readonly AccountService $accounts,
        private readonly LibraryService $libraries,
        private readonly LibraryAccess $libraryAccess,
        private readonly GrantService $grants,
    ) {
    }

    /**
     * @return int the libraries switched off because the account is now a member
     *
     * @throws IdentityException
     */
    public function setRole(int $actorId, int $userId, string $role, ?string $address): int
    {
        $changed = $this->accounts->setRole($actorId, $userId, $role, $address);

        if (! $changed || $role !== AccountService::ROLE_MEMBER) {
            return 0;
        }

        // A member keeps only libraries built from folders given to them.
        return $this->libraryAccess->disableUngranted(new Actor($actorId, true), $userId);
    }

    /**
     * @throws IdentityException
     */
    public function setPassword(int $actorId, int $userId, #[SensitiveParameter] string $password, ?string $address): void
    {
        $this->accounts->setPassword($actorId, $userId, $password, $address);
        $this->grants->revokeAccount($userId, 'password_reset');
    }

    /**
     * @throws IdentityException
     */
    public function disable(int $actorId, int $userId, ?string $address): void
    {
        $this->accounts->disable($actorId, $userId, $address);
        $this->grants->revokeAccount($userId, 'account_disabled');
    }

    /**
     * @throws IdentityException while the account owns a library
     */
    public function delete(int $actorId, int $userId, ?string $address): void
    {
        if ($this->librariesOf($userId) !== []) {
            throw IdentityException::invalid(['account' => lang('Admin.users.ownsLibraries')]);
        }

        $this->accounts->delete($actorId, $userId, $address);
    }

    /**
     * @return list<Library> those the account owns
     */
    public function librariesOf(int $userId): array
    {
        return array_values(array_filter(
            $this->libraries->all(),
            static fn (Library $library): bool => $library->ownerUserId === $userId,
        ));
    }
}
