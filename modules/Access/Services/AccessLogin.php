<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\SignInService;
use SensitiveParameter;

/**
 * Turns a proven identity (an email code or an administrator's password) into a session for the
 * kind of client that asked: a browser cookie, or an app's credentials. One place, so the browser
 * login page, the API and the approval of a browser-assisted sign-in all behave the same.
 */
final class AccessLogin
{
    public function __construct(
        private readonly SignInService $signIn,
        private readonly AppCredentials $credentials,
        private readonly Members $members,
        private readonly AccountService $accounts,
    ) {
    }

    /**
     * Only an administrator may use a password; a member who tries gets the answer a wrong
     * password gets elsewhere, so the endpoint does not reveal who is a member.
     *
     * @throws AccessException|IdentityException
     */
    public function adminPassword(string $username, #[SensitiveParameter] string $password, string $address): User
    {
        $user = $this->signIn->verifyCredentials($username, $password, $address);

        if (! $this->accounts->isAdmin((int) $user->id)) {
            throw AccessException::make('password_not_allowed', 403);
        }

        if ($this->members->state((int) $user->id) === 'suspended') {
            throw AccessException::make('account_suspended', 403);
        }

        return $user;
    }

    /**
     * @param array{kind?: string, name?: ?string, platform?: ?string} $client
     *
     * @return array<string, mixed>
     *
     * @throws AccessException
     */
    public function complete(User $user, array $client, string $address): array
    {
        if (($client['kind'] ?? 'browser') === 'app') {
            $issued = $this->credentials->issue($user, (string) ($client['name'] ?? ''), (string) ($client['platform'] ?? ''), false, $address);

            return $this->credentialsDocument($user, $issued);
        }

        $expires = $this->signIn->startSession($user, $address);

        return [
            'account'    => $this->account($user),
            'identity'   => service('activeProfile')->current($user)->toIdentityArray(),
            'csrf_token' => csrf_hash(),
            'session'    => ['expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires)],
        ];
    }

    /**
     * @param array<string, mixed> $issued the answer of AppCredentials::issue()
     *
     * @return array<string, mixed>
     */
    public function credentialsDocument(User $user, array $issued): array
    {
        /** @var Device $device */
        $device = $issued['device'];

        return [
            'account'           => $this->account($user),
            'identity'          => service('activeProfile')->current($user)->toIdentityArray(),
            'device'            => ['id' => $device->id, 'name' => $device->name, 'platform' => $device->platform, 'scope' => $device->scope],
            'access_token'      => $issued['access_token'],
            'access_expires_in' => $issued['access_expires_in'],
            'refresh_token'     => $issued['refresh_token'],
        ];
    }

    /** @return array<string, mixed> */
    public function account(User $user): array
    {
        $row   = $this->members->byUser((int) $user->id);
        $email = $row !== null && ! str_ends_with((string) $row['email'], '@pms.invalid') ? (string) $row['email'] : null;

        return [
            'id'         => (int) $user->id,
            'email'      => $email,
            'username'   => (string) $user->username,
            'role'       => $user->inGroup(AccountService::ROLE_ADMIN) ? 'admin' : 'member',
            'membership' => [
                'state'             => $this->members->state((int) $user->id),
                'access_expires_at' => $row === null || $row['access_expires_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['access_expires_at']),
            ],
        ];
    }
}
