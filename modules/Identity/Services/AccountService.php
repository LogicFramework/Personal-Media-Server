<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Shield\Entities\User;
use SensitiveParameter;

/**
 * Creates accounts. There is no self-registration: only the command line calls
 * this until the administration pages exist.
 */
class AccountService
{
    public const ROLE_ADMIN  = 'admin';
    public const ROLE_MEMBER = 'member';

    public function __construct(private readonly AuditLog $audit)
    {
    }

    /**
     * @return list<array{id: int, username: string, isAdmin: bool}> Ordered by username.
     */
    public function all(): array
    {
        $accounts = array_map(static fn (User $user): array => [
            'id'       => (int) $user->id,
            'username' => (string) $user->username,
            'isAdmin'  => $user->inGroup(self::ROLE_ADMIN),
        ], auth()->getProvider()->orderBy('username')->findAll());

        return array_values($accounts);
    }

    public function isAdmin(int $userId): bool
    {
        return auth()->getProvider()->findById($userId)?->inGroup(self::ROLE_ADMIN) ?? false;
    }

    /**
     * @throws IdentityException
     */
    public function create(string $username, #[SensitiveParameter] string $password, string $role): User
    {
        if (! in_array($role, [self::ROLE_ADMIN, self::ROLE_MEMBER], true)) {
            throw IdentityException::invalid(['role' => lang('Identity.error.role')]);
        }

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

        $strength = service('passwords')->check($password, $user);

        if (! $strength->isOK()) {
            throw IdentityException::invalid(['password' => (string) $strength->reason()]);
        }

        // Shield keys the password identity on an e-mail address. PMS sends no
        // mail, so it stores a unique placeholder in a reserved domain.
        $user->email    = $username . '@pms.invalid';
        $user->password = $password;

        $db = db_connect();
        $db->transException(true)->transStart();

        $users->save($user);
        $saved = $users->findById($users->getInsertID());
        $saved->addGroup($role);
        $this->audit->record('account.created', (int) $saved->id, context: ['role' => $role]);

        $db->transComplete();

        return $saved;
    }
}
