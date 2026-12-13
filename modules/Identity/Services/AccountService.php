<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Closure;
use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Entities\User;
use SensitiveParameter;
use Throwable;

/**
 * Accounts and their roles. There is no self-registration: the command line and
 * the administration pages create them. Callers check that the one acting is an
 * administrator; the rules that keep an administrator able to sign in are here.
 */
class AccountService
{
    public const ROLE_ADMIN  = 'admin';
    public const ROLE_MEMBER = 'member';

    /** Event, with the account id and its email (or null): an account was created. */
    public const CREATED = 'account.created';

    /** Event, with the account id: an account changed its own password. */
    public const PASSWORD_CHANGED = 'account.password_changed';

    public function __construct(
        private readonly AuditLog $audit,
        private readonly SignInService $signIn,
    ) {
    }

    /**
     * @return list<array{id: int, username: string, isAdmin: bool, isDisabled: bool}> Ordered by username.
     */
    public function all(): array
    {
        return array_map(static fn (User $user): array => [
            'id'         => (int) $user->id,
            'username'   => (string) $user->username,
            'isAdmin'    => $user->inGroup(self::ROLE_ADMIN),
            'isDisabled' => $user->isBanned(),
        ], auth()->getProvider()->orderBy('username')->findAll());
    }

    public function isAdmin(int $userId): bool
    {
        return auth()->getProvider()->findById($userId)?->inGroup(self::ROLE_ADMIN) ?? false;
    }

    /**
     * @throws IdentityException
     */
    public function get(int $userId): User
    {
        return auth()->getProvider()->findById($userId) ?? throw IdentityException::accountNotFound();
    }

    /**
     * @param int|null $actorId the administrator creating it; null on the command line
     *
     * @throws IdentityException
     */
    public function create(string $username, #[SensitiveParameter] string $password, string $role, ?int $actorId = null, ?string $email = null): User
    {
        $this->checkRole($role);

        $username = mb_strtolower(trim($username));
        $users    = auth()->getProvider();

        $validation = service('validation', null, false);
        $validation->setRules(['username' => config('Auth')->usernameValidationRules]);

        if (! $validation->run(['username' => $username])) {
            throw IdentityException::invalid(['username' => lang('Identity.error.username')]);
        }

        if ($users->withDeleted()->where('username', $username)->first() !== null) {
            throw IdentityException::invalid(['username' => lang('Identity.error.usernameTaken')]);
        }

        // The "e-mail" is only the username here, so that the strength check does
        // not treat the placeholder domain below as personal information.
        $user = new User(['username' => $username, 'email' => $username, 'active' => true]);

        $this->checkPassword($password, $user);

        // Shield keys the password identity on an e-mail address. PMS sends no
        // mail, so it stores a unique placeholder in a reserved domain.
        $user->email    = $username . '@pms.invalid';
        $user->password = $password;

        $db = db_connect();
        $db->transException(true)->transStart();

        $users->save($user);
        $saved = $users->findById($users->getInsertID());
        $saved->addGroup($role);
        // The one identity of the account, made with it (contract revision 2).
        $db->query(
            'INSERT OR IGNORE INTO profiles (user_id, name, avatar, locale) VALUES (?, ?, ?, ?)',
            [(int) $saved->id, mb_substr($username, 0, 30), 'fox', config('App')->defaultLocale],
        );
        $this->audit->record('account.created', (int) $saved->id, context: ['role' => $role, 'by' => $actorId]);
        Events::trigger(self::CREATED, (int) $saved->id, $email);

        $db->transComplete();

        return $saved;
    }

    /**
     * @return bool false when the account had this role already
     *
     * @throws IdentityException
     */
    public function setRole(int $actorId, int $userId, string $role, ?string $address = null): bool
    {
        $this->checkRole($role);

        return $this->asAdmin($actorId, $userId, function (User $user) use ($actorId, $role, $address): bool {
            if ($user->inGroup(self::ROLE_ADMIN) === ($role === self::ROLE_ADMIN)) {
                return false;
            }

            $user->syncGroups($role);
            $this->audit->record('account.role_changed', $actorId, address: $address, context: ['account' => (int) $user->id, 'role' => $role]);

            return true;
        });
    }

    /**
     * A disabled account cannot sign in, and its sessions end.
     *
     * @throws IdentityException
     */
    public function disable(int $actorId, int $userId, ?string $address = null): void
    {
        $this->asAdmin($actorId, $userId, function (User $user) use ($actorId, $address): bool {
            $user->ban();
            // So that enabling it again does not revive old sessions.
            $this->signIn->revokeSessions((int) $user->id);
            $this->audit->record('account.disabled', $actorId, address: $address, context: ['account' => (int) $user->id]);

            return true;
        });
    }

    /**
     * @throws IdentityException
     */
    public function enable(int $actorId, int $userId, ?string $address = null): void
    {
        $this->asAdmin($actorId, $userId, function (User $user) use ($actorId, $address): bool {
            $user->unBan();
            $this->audit->record('account.enabled', $actorId, address: $address, context: ['account' => (int) $user->id]);

            return true;
        });
    }

    /**
     * A new password, for an account of someone else or one's own. Other
     * sessions of the account end.
     *
     * @throws IdentityException
     */
    public function setPassword(int $actorId, int $userId, #[SensitiveParameter] string $password, ?string $address = null): void
    {
        $this->storePassword($this->get($userId), $password, 'account.password_reset', $actorId, $address);
    }

    /**
     * An account changes its own password, proving it knows the current one.
     * Its other sessions end and its playback sessions are revoked; the session
     * making the request stays.
     *
     * @throws IdentityException
     */
    public function changeOwnPassword(
        int $userId,
        #[SensitiveParameter]
        string $current,
        #[SensitiveParameter]
        string $password,
        string $address,
    ): void {
        $user = $this->get($userId);
        $this->signIn->verifyPassword($user, $current, $address);
        $this->storePassword($user, $password, 'account.password_changed', $userId, $address);

        // For what else belongs to the account's sessions, such as playback grants.
        Events::trigger(self::PASSWORD_CHANGED, $userId);
    }

    /**
     * @throws IdentityException
     */
    private function storePassword(User $user, #[SensitiveParameter] string $password, string $event, int $actorId, ?string $address): void
    {
        $this->checkPassword($password, $user);
        // Hashed here, before the transaction takes the write lock.
        $user->password = $password;

        $db = db_connect();
        $db->transException(true)->transStart();

        auth()->getProvider()->save($user);
        $this->signIn->revokeSessions((int) $user->id);
        $this->audit->record($event, $actorId, address: $address, context: ['account' => (int) $user->id]);

        $db->transComplete();
    }

    /**
     * Removes the account with its profiles and everything they own. Libraries
     * are not removed with it: the database refuses while it owns one.
     *
     * @throws IdentityException
     */
    public function delete(int $actorId, int $userId, ?string $address = null): void
    {
        $this->asAdmin($actorId, $userId, function (User $user) use ($actorId, $address): bool {
            auth()->getProvider()->delete((int) $user->id, true);
            $this->signIn->forgetSessions((int) $user->id);
            $this->audit->record('account.deleted', $actorId, address: $address, context: [
                'account'  => (int) $user->id,
                'username' => (string) $user->username,
            ]);

            return true;
        });
    }

    /**
     * Runs a change of another account's rights. Two administrators acting on
     * each other at once cannot leave the server without one: changes take turns,
     * and the one acting must still be an administrator when its turn comes.
     *
     * @param Closure(User): bool $change
     *
     * @throws IdentityException
     */
    private function asAdmin(int $actorId, int $userId, Closure $change): bool
    {
        if ($actorId === $userId) {
            throw IdentityException::ownAccount();
        }

        $db = db_connect();
        $db->transException(true)->transStart();

        try {
            $actor = $this->get($actorId);

            if ($actor->isBanned() || ! $actor->inGroup(self::ROLE_ADMIN)) {
                throw IdentityException::notAdministrator();
            }

            $result = $change($this->get($userId));
        } catch (Throwable $e) {
            $db->transRollback();

            throw $e;
        }

        $db->transComplete();

        return $result;
    }

    /**
     * @throws IdentityException
     */
    private function checkRole(string $role): void
    {
        if (! in_array($role, [self::ROLE_ADMIN, self::ROLE_MEMBER], true)) {
            throw IdentityException::invalid(['role' => lang('Identity.error.role')]);
        }
    }

    /**
     * @throws IdentityException
     */
    private function checkPassword(#[SensitiveParameter] string $password, User $user): void
    {
        $strength = service('passwords')->check($password, $user);

        if (! $strength->isOK()) {
            throw IdentityException::invalid(['password' => (string) $strength->reason()]);
        }
    }
}
