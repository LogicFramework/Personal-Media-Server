<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\IdentityTestCase;
use Modules\Library\Services\Actor;

/**
 * Whether an account acts as an administrator decides what it sees of every library.
 *
 * @internal
 */
final class ActorTest extends IdentityTestCase
{
    public function testAnAdministratorActsAsOne(): void
    {
        $admin = $this->createAccount('keeper', AccountService::ROLE_ADMIN);

        $this->assertEquals(new Actor((int) $admin->id, true), Actor::of($admin));
    }

    public function testAMemberDoesNot(): void
    {
        $member = $this->createAccount('anamaria');

        $this->assertEquals(new Actor((int) $member->id, false), Actor::of($member));
    }
}
