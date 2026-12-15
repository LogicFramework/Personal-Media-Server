<?php

declare(strict_types=1);

namespace Modules\Access\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\DeviceTestCase;

/**
 * Tests of invitation-only admission and email codes: mail is captured in memory, the clock is
 * controlled with travel(), and no real SMTP or CAPTCHA service is contacted.
 */
abstract class AccessTestCase extends DeviceTestCase
{
    protected FakeMail $mail;

    protected function setUp(): void
    {
        parent::setUp();

        // Admin pages build services that need the cache folder; CI has no `pms_cachePath` (nothing is written there).
        config(Pms::class)->cachePath = sys_get_temp_dir() . '/pms-access-test-cache';
        $this->mail = new FakeMail();
        $this->configureMail();
    }

    protected function tearDown(): void
    {
        Services::resetSingle('mailTransport');

        parent::tearDown();
    }

    protected function configureMail(): void
    {
        Services::injectMock('mailTransport', $this->mail);
        service('mailSettings')->save(['host' => 'smtp.example.test', 'port' => 587, 'tls' => 'starttls', 'username' => 'u', 'password' => 'p', 'from_email' => 'noreply@example.test', 'from_name' => 'Test']);
        $this->freshServices();
        Services::injectMock('mailTransport', $this->mail);
    }

    /** An administrator with a verified email, as setup creates one. */
    protected function admin(string $name = 'boss', string $email = 'boss@example.test'): User
    {
        return service('accounts')->create($name, self::PASSWORD, AccountService::ROLE_ADMIN, null, $email);
    }

    /** A member the way the product makes one: an invitation accepted with a code. */
    protected function member(string $email = 'ana@example.test', array $scopes = [['scope' => 'all']], array $limits = []): User
    {
        $admin  = $this->admin('inviter' . random_int(1, 99999), 'inviter' . random_int(1, 99999) . '@example.test');
        $invite = service('invitations')->create((int) $admin->id, ['kind' => 'email', 'email' => $email, 'scopes' => $scopes, 'limits' => $limits]);

        $answer = service('loginChallenges')->start($email, 'invitation', $invite['token'], ['kind' => 'browser'], '10.0.0.1', 'en');

        return service('loginChallenges')->verify($answer['transaction_id'], (string) $this->mail->lastCode($email))['user'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function startCode(string $email, string $purpose = 'login', ?string $token = null, array $client = ['kind' => 'browser']): array
    {
        return service('loginChallenges')->start($email, $purpose, $token, $client, '10.0.0.1', 'en');
    }
}
