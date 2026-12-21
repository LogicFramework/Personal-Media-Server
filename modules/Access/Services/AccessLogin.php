<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\DeviceService;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\SignInService;
use Modules\Identity\Services\TwoFactor;
use SensitiveParameter;

/**
 * Turns a proven identity (an email code or an administrator's password) into a session for the
 * kind of client that asked: a browser cookie, an app's credentials, or a revision 1 device token.
 * One place, so the browser login page, the API and the approval of a browser-assisted sign-in all
 * behave the same, and so that an account with two-factor sign-in is asked for its second factor on
 * every path (ACC-03): complete() never opens anything for such an account; only
 * completeTwoFactor() does, after a correct code.
 */
final class AccessLogin
{
    public function __construct(
        private readonly SignInService $signIn,
        private readonly AppCredentials $credentials,
        private readonly Members $members,
        private readonly AccountService $accounts,
        private readonly TwoFactor $twoFactor,
        private readonly DeviceService $devices,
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
     * The first factor is proven. Without two-factor sign-in this opens the session or issues the
     * credentials; with it, it opens a challenge and refuses with `two_factor_required`, whose
     * `challenge_token` completeTwoFactor() takes with the code.
     *
     * @param array{kind?: string, name?: ?string, platform?: ?string} $client kind: browser, app or device (revision 1 token)
     *
     * @return array<string, mixed>
     *
     * @throws AccessException|IdentityException
     */
    public function complete(User $user, array $client, string $address): array
    {
        if ($this->twoFactor->isEnabled((int) $user->id)) {
            $challenge = $this->twoFactor->challenge($user, $client, $address);

            throw AccessException::make('two_factor_required', 401, [
                'challenge_token' => $challenge['token'],
                'expires_in'      => $challenge['expires_in'],
                'methods'         => ['totp', 'recovery_code'],
            ]);
        }

        return $this->finish($user, $client, $address);
    }

    /**
     * The second step: a correct authenticator or recovery code opens what the first step was for,
     * for the client named then.
     *
     * @return array{client: array{kind: string, name: ?string, platform: ?string}, document: array<string, mixed>}
     *
     * @throws AccessException|IdentityException
     */
    public function completeTwoFactor(string $token, #[SensitiveParameter] string $code, string $address): array
    {
        $result = $this->twoFactor->verify($token, $code, $address);
        $userId = (int) $result['user']->id;

        // Suspended or banned during the few minutes between the two steps.
        if ($result['user']->isBanned() || $this->members->state($userId) === 'suspended') {
            throw AccessException::make('account_suspended', 403);
        }

        if (! $this->signIn->mayStillUse($userId)) {
            throw AccessException::make('access_expired', 403);
        }

        return ['client' => $result['client'], 'document' => $this->finish($result['user'], $result['client'], $address)];
    }

    /**
     * @param array{kind?: string, name?: ?string, platform?: ?string} $client
     *
     * @return array<string, mixed>
     *
     * @throws AccessException|IdentityException
     */
    private function finish(User $user, array $client, string $address): array
    {
        $kind = $client['kind'] ?? 'browser';

        if ($kind === 'app') {
            $issued = $this->credentials->issue($user, (string) ($client['name'] ?? ''), (string) ($client['platform'] ?? ''), false, $address);

            return $this->credentialsDocument($user, $issued);
        }

        if ($kind === 'device') {
            $issued = $this->devices->create($user, (string) ($client['name'] ?? ''), (string) ($client['platform'] ?? ''), false, $address);

            return [
                'token'   => $issued->token,
                'device'  => ['id' => $issued->device->id, 'name' => $issued->device->name, 'platform' => $issued->device->platform, 'scope' => $issued->device->scope],
                'account' => [
                    'id'       => (int) $user->id,
                    'username' => (string) $user->username,
                    'role'     => $user->inGroup(AccountService::ROLE_ADMIN) ? AccountService::ROLE_ADMIN : AccountService::ROLE_MEMBER,
                ],
            ];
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
