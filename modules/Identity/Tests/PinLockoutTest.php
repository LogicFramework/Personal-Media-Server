<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use Closure;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;
use Modules\Identity\Models\ProfileModel;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\Profile;
use Modules\Identity\Services\ProfileService;
use Modules\Identity\Services\Proof;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * @internal
 */
final class PinLockoutTest extends IdentityTestCase
{
    private User $account;
    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        Time::setTestNow('2026-12-04 12:00:00', 'UTC');
        $this->account = $this->createAccount('member');
        $this->profile = $this->createProfile($this->account, 'Maya', '4821');
    }

    public function testFiveFailuresLockTheProfileForFiveMinutes(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('invalid_pin', $this->tryPin('0000'));
        }

        $this->assertSame('pin_locked', $this->tryPin('0000'));
        $this->assertSame('pin_locked', $this->tryPin('4821'), 'The right PIN must not open a locked profile.');
        $this->seeInDatabase('audit_events', ['event' => 'profile.pin_locked', 'profile_id' => $this->profile->id]);

        $this->travel(299);
        $this->assertSame('pin_locked', $this->tryPin('4821'));

        $this->travel(2);
        $this->assertSame('ok', $this->tryPin('4821'));
    }

    public function testEachRepeatedLockoutDoubles(): void
    {
        foreach ([300, 600, 1200] as $expected) {
            $this->assertSame($expected, $this->lockOut());
            $this->travel($expected + 1);
        }
    }

    public function testTheCorrectPinResetsTheCounters(): void
    {
        $this->lockOut();
        $this->travel(301);
        $this->assertSame('ok', $this->tryPin('4821'));

        $this->assertSame(300, $this->lockOut());
    }

    public function testTheAccountPasswordUnlocks(): void
    {
        $this->lockOut();

        $this->assertSame('ok', $this->attempt(new Proof(password: self::PASSWORD)));

        $this->seeInDatabase('profiles', ['id' => $this->profile->id, 'pin_lockouts' => 0, 'pin_locked_until' => null]);
        $this->assertSame('ok', $this->tryPin('4821'));
    }

    public function testGuessingTheAccountPasswordToUnlockIsThrottled(): void
    {
        $codes = [];

        for ($i = 0; $i <= config('Identity')->attemptsPerUsername; $i++) {
            $codes[] = $this->attempt(new Proof(password: 'wrong-password'));
        }

        $this->assertSame('too_many_attempts', array_pop($codes));
        $this->assertSame(['invalid_password'], array_values(array_unique($codes)));
    }

    public function testALockedProfileCannotBeChangedWithItsPin(): void
    {
        $this->lockOut();

        $this->expectException(IdentityException::class);

        service('profiles')->update($this->account, $this->profile->id, ['pin' => null], new Proof('4821'));
    }

    public function testLockingOneProfileLeavesOthersOpen(): void
    {
        $other = $this->createProfile($this->account, 'Sam', '2580');
        $this->lockOut();

        service('profiles')->authorize($this->account, $other->id, new Proof('2580'));

        $this->seeInDatabase('profiles', ['id' => $other->id, 'pin_failed_attempts' => 0]);
    }

    /**
     * Guesses that arrive while others are still being verified: each verification
     * below starts the next guess, as parallel requests would.
     */
    public function testGuessesInFlightTogetherCannotPassTheLockout(): void
    {
        $profiles = $this->watchedProfiles();
        $outcomes = [];
        $guesses  = ['0001', '0002', '0003', '0004', '4821'];

        // @phpstan-ignore property.notFound
        $profiles->during = function () use ($profiles, &$outcomes, &$guesses): void {
            $pin = array_shift($guesses);

            if ($pin !== null) {
                $outcomes[$pin] = $this->attempt(new Proof($pin), $profiles);
            }
        };

        $first = $this->attempt(new Proof('0000'), $profiles);

        $this->assertSame(config('Identity')->pinMaxAttempts, $profiles->verified); // @phpstan-ignore property.notFound
        // The right PIN came sixth: refused without having been looked at.
        $this->assertSame('pin_locked', $outcomes['4821']);
        $this->assertSame('invalid_pin', $first);
        $this->assertSame('pin_locked', $this->tryPin('4821'));
        $this->assertSame(1, $this->db->table('audit_events')->where('event', 'profile.pin_locked')->countAllResults());
    }

    public function testThePinIsVerifiedOutsideTheWriteTransaction(): void
    {
        $profiles = $this->watchedProfiles();

        $this->assertSame('ok', $this->attempt(new Proof('4821'), $profiles));
        $this->assertSame(0, $profiles->depth); // @phpstan-ignore property.notFound
        $this->seeInDatabase('profiles', ['id' => $this->profile->id, 'pin_failed_attempts' => 0, 'pin_lockouts' => 0]);
    }

    public function testTheRightPinAsTheLastAllowedGuessOpensAndLeavesNoLock(): void
    {
        for ($i = 0; $i < config('Identity')->pinMaxAttempts - 1; $i++) {
            $this->tryPin('0000');
        }

        $this->assertSame('ok', $this->tryPin('4821'));
        $this->seeInDatabase('profiles', ['id' => $this->profile->id, 'pin_locked_until' => null, 'pin_failed_attempts' => 0]);
        $this->dontSeeInDatabase('audit_events', ['event' => 'profile.pin_locked']);
    }

    private function watchedProfiles(): ProfileService
    {
        return new class (model(ProfileModel::class, false), service('signIn'), service('auditLog'), config(Identity::class)) extends ProfileService {
            public ?Closure $during = null;
            public int $verified    = 0;
            public int $depth       = -1;

            protected function pinMatches(string $pin, string $hash): bool
            {
                $this->verified++;
                $this->depth = db_connect()->transDepth;

                if ($this->during !== null) {
                    ($this->during)();
                }

                return parent::pinMatches($pin, $hash);
            }
        };
    }

    private function lockOut(): int
    {
        for ($i = 0; $i < 4; $i++) {
            $this->tryPin('0000');
        }

        try {
            service('profiles')->authorize($this->account, $this->profile->id, new Proof('0000'));
        } catch (IdentityException $e) {
            $this->assertSame('pin_locked', $e->errorCode);

            return $e->retryAfter;
        }

        $this->fail('The profile was not locked.');
    }

    private function tryPin(string $pin): string
    {
        return $this->attempt(new Proof($pin));
    }

    private function attempt(Proof $proof, ?ProfileService $profiles = null): string
    {
        try {
            ($profiles ?? service('profiles'))->authorize($this->account, $this->profile->id, $proof);
        } catch (IdentityException $e) {
            return $e->errorCode;
        }

        return 'ok';
    }
}
