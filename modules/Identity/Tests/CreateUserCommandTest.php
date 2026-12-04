<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Test\StreamFilterTrait;
use Modules\Identity\Commands\CreateUser;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * @internal
 */
final class CreateUserCommandTest extends IdentityTestCase
{
    use StreamFilterTrait;

    protected function tearDown(): void
    {
        CreateUser::$inputStream = 'php://stdin';

        parent::tearDown();
    }

    public function testCreatesTheFirstAdministrator(): void
    {
        $this->pipe(self::PASSWORD);

        command('pms:user:create Boss --admin --password-stdin');

        $this->assertStringContainsString('boss', $this->getStreamFilterBuffer());
        $this->assertStringNotContainsString(self::PASSWORD, $this->getStreamFilterBuffer());

        $user = auth()->getProvider()->findByCredentials(['username' => 'boss']);
        $this->assertTrue($user->inGroup('admin'));
        $this->seeInDatabase('audit_events', ['event' => 'account.created', 'user_id' => $user->id]);
    }

    public function testCreatesAMemberByDefault(): void
    {
        $this->pipe(self::PASSWORD);

        command('pms:user:create guest --password-stdin');

        $user = auth()->getProvider()->findByCredentials(['username' => 'guest']);
        $this->assertTrue($user->inGroup('member'));
        $this->assertFalse($user->inGroup('admin'));
    }

    public function testRefusesAShortPassword(): void
    {
        $this->pipe('Ab3-short');

        command('pms:user:create boss --admin --password-stdin');

        $this->dontSeeInDatabase('users', ['username' => 'boss']);
    }

    public function testRefusesDuplicateAndMalformedUsernames(): void
    {
        $this->createAccount('boss');

        foreach (['BOSS', 'a', 'no spaces', 'x@y.example'] as $username) {
            try {
                $this->createAccount($username);
                $this->fail("Accepted {$username}");
            } catch (IdentityException $e) {
                $this->assertArrayHasKey('username', $e->errors);
            }
        }
    }

    private function pipe(string $password): void
    {
        $file = tempnam(sys_get_temp_dir(), 'pms');
        file_put_contents($file, $password . "\n");
        CreateUser::$inputStream = $file;
    }
}
