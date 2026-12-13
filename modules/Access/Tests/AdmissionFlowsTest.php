<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\I18n\Time;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\AppCredentials;
use Modules\Access\Services\Captcha;
use Modules\Access\Services\Invitations;
use Modules\Access\Services\Recovery;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Identity\Services\WebSessions;

/**
 * Admission, sessions and credentials of contract revision 2: what an invitation may and may not
 * do, how long a sign-in lasts, how an app's credentials rotate, and how failures of mail and
 * CAPTCHA behave. The clock is controlled; nothing leaves the process.
 */
final class AdmissionFlowsTest extends AccessTestCase
{
    private function link(array $in = []): array
    {
        $admin = $this->admin('linker' . random_int(1, 99999), 'linker' . random_int(1, 99999) . '@example.test');

        return service('invitations')->create((int) $admin->id, $in + ['kind' => 'link', 'scopes' => [['scope' => 'all']]]);
    }

    private function join(string $token, string $email): \CodeIgniter\Shield\Entities\User
    {
        $answer = $this->startCode($email, 'invitation', $token);

        return service('loginChallenges')->verify($answer['transaction_id'], (string) $this->mail->lastCode($email))['user'];
    }

    public function testLookingAtAnInvitationOrAskingForACodeConsumesNoUse(): void
    {
        $invite = $this->link(['max_uses' => 1]);

        $row = service('invitations')->usable($invite['token']);
        $this->assertNotNull($row);
        service('invitations')->preview($row, 'Server');
        $this->startCode('first@example.test', 'invitation', $invite['token']);

        $this->assertSame(0, (int) service('invitations')->byToken($invite['token'])['uses']);
    }

    public function testTheLastUseOfALinkGoesToTheFirstVerifierOnly(): void
    {
        $invite = $this->link(['max_uses' => 1]);

        // Both asked for a code while a use was still free; only one verification can win it.
        $a = $this->startCode('a@example.test', 'invitation', $invite['token']);
        $b = $this->startCode('b@example.test', 'invitation', $invite['token']);

        service('loginChallenges')->verify($a['transaction_id'], (string) $this->mail->lastCode('a@example.test'));

        try {
            service('loginChallenges')->verify($b['transaction_id'], (string) $this->mail->lastCode('b@example.test'));
            $this->fail('A second person took the last use.');
        } catch (AccessException $e) {
            $this->assertContains($e->errorCode, ['invitation_not_found', 'invalid_code']);
        }

        $this->assertNull(service('members')->byEmail('b@example.test'));
        $this->assertSame(1, (int) service('invitations')->byToken($invite['token'])['uses']);
    }

    public function testAcceptingTwiceByTheSameMemberChangesNothing(): void
    {
        $invite = $this->link(['max_uses' => 5]);
        $first  = $this->join($invite['token'], 'ana@example.test');
        $again  = $this->join($invite['token'], 'ana@example.test');

        $this->assertSame((int) $first->id, (int) $again->id);
        $this->assertSame(1, (int) service('invitations')->byToken($invite['token'])['uses']);
    }

    public function testAnExpiredOrRevokedInvitationAdmitsNobody(): void
    {
        $invite = $this->link(['expiry' => '24h']);
        $this->travel(86400 + 1);
        $this->assertSame('expired', Invitations::stateOf(service('invitations')->byToken($invite['token'])));

        $answer = $this->startCode('late@example.test', 'invitation', $invite['token']);
        $this->assertSame(0, $this->mail->countTo('late@example.test'));

        try {
            service('loginChallenges')->verify($answer['transaction_id'], '000000');
            $this->fail('An expired invitation admitted someone.');
        } catch (AccessException $e) {
            $this->assertSame('invalid_code', $e->errorCode);
        }

        $revoked = $this->link();
        service('invitations')->revoke(1, (int) service('invitations')->byToken($revoked['token'])['id']);
        $this->assertNull(service('invitations')->usable($revoked['token']));
    }

    public function testANamedInvitationCannotBeTakenByAnotherAddress(): void
    {
        $admin  = $this->admin();
        $invite = service('invitations')->create((int) $admin->id, ['kind' => 'email', 'email' => 'named@example.test', 'scopes' => [['scope' => 'all']]]);

        $this->startCode('someone.else@example.test', 'invitation', $invite['token']);
        $this->assertSame(0, $this->mail->countTo('someone.else@example.test'));
    }

    public function testALinkNeverRestoresASuspendedMember(): void
    {
        $invite = $this->link(['max_uses' => 5]);
        $member = $this->join($invite['token'], 'ana@example.test');
        $admin  = $this->admin();

        service('members')->suspend((int) $admin->id, (int) $member->id);

        $answer = $this->startCode('ana@example.test', 'invitation', $invite['token']);
        $this->assertSame(0, $this->mail->countTo('ana@example.test') - 1, 'No new mail for a suspended member.');

        try {
            service('loginChallenges')->verify($answer['transaction_id'], (string) $this->mail->lastCode('ana@example.test'));
            $this->fail('A suspended member came back through a link.');
        } catch (AccessException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('suspended', service('members')->state((int) $member->id));
    }

    public function testABrowserSignInLastsSixCalendarMonthsAndNotLonger(): void
    {
        $member = $this->member();
        $web    = new WebSessions(db_connect());
        $start  = Time::now()->getTimestamp();
        $s      = $web->start((int) $member->id, '10.0.0.1');

        $this->assertSame(WebSessions::expiryFor($start), $s['expires_at']);
        $this->assertTrue($web->touch($s['token'], (int) $member->id));

        Time::setTestNow(Time::createFromTimestamp($s['expires_at'] - 1, 'UTC'));
        $this->assertTrue($web->touch($s['token'], (int) $member->id));

        Time::setTestNow(Time::createFromTimestamp($s['expires_at'], 'UTC'));
        $this->assertFalse($web->touch($s['token'], (int) $member->id));
    }

    public function testASessionOfAnotherAccountIsNotAccepted(): void
    {
        $a   = $this->member('a@example.test');
        $b   = $this->member('b@example.test');
        $web = new WebSessions(db_connect());
        $s   = $web->start((int) $a->id, '10.0.0.1');

        $this->assertFalse($web->touch($s['token'], (int) $b->id));
    }

    public function testSuspensionEndsBrowserSessionsAndAppCredentials(): void
    {
        $member = $this->member();
        $admin  = $this->admin();
        $web    = new WebSessions(db_connect());
        $s      = $web->start((int) $member->id, '10.0.0.1');
        $cred   = service('appCredentials')->issue($member, 'Phone', 'android', false, '10.0.0.1');

        service('members')->suspend((int) $admin->id, (int) $member->id);

        $this->assertFalse($web->touch($s['token'], (int) $member->id));
        $this->expectException(AccessException::class);
        service('appCredentials')->refresh($cred['refresh_token'], '10.0.0.1');
    }

    public function testAccessEndingOnADateStopsTheMember(): void
    {
        $member = $this->member();
        $admin  = $this->admin();
        service('members')->setLimits((int) $admin->id, (int) $member->id, [], Time::now()->getTimestamp() + 3600);
        $this->assertSame('active', service('members')->state((int) $member->id));

        $this->travel(3601);
        $this->assertSame('expired', service('members')->state((int) $member->id));
        $this->assertFalse(service('members')->mayUse((int) $member->id));
    }

    public function testRefreshRotatesAndAReuseEndsTheDevice(): void
    {
        $member = $this->member();
        $first  = service('appCredentials')->issue($member, 'Phone', 'android', false, '10.0.0.1');

        $second = service('appCredentials')->refresh($first['refresh_token'], '10.0.0.1');
        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->assertNotSame($first['access_token'], $second['access_token']);

        // The old token again, at once: a conflict, not theft.
        try {
            service('appCredentials')->refresh($first['refresh_token'], '10.0.0.1');
            $this->fail('A used refresh token worked.');
        } catch (AccessException $e) {
            $this->assertSame('refresh_conflict', $e->errorCode);
        }

        // After the grace period the same reuse is theft: the device and its newest token end.
        $this->travel(AppCredentials::REUSE_GRACE + 1);

        try {
            service('appCredentials')->refresh($first['refresh_token'], '10.0.0.1');
            $this->fail('A stolen refresh token worked.');
        } catch (AccessException $e) {
            $this->assertSame('refresh_reuse_detected', $e->errorCode);
        }

        $this->expectException(AccessException::class);
        service('appCredentials')->refresh($second['refresh_token'], '10.0.0.1');
    }

    public function testTheDeviceLimitRefusesAnotherDevice(): void
    {
        $member = $this->member('lim@example.test', [['scope' => 'all']], ['max_devices' => 1]);
        service('appCredentials')->issue($member, 'Phone', 'android', false, '10.0.0.1');

        try {
            service('appCredentials')->issue($member, 'Tablet', 'android', false, '10.0.0.1');
            $this->fail('The limit was not applied.');
        } catch (AccessException $e) {
            $this->assertSame('device_limit_reached', $e->errorCode);
            $this->assertSame(409, $e->status);
        }
    }

    public function testNativeSignInNeedsApprovalAndTheMatchingVerifier(): void
    {
        $member   = $this->member();
        $verifier = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
        $chal     = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $native   = service('nativeAuth');

        $start = $native->start('Living room TV', 'google_tv', 'state-0123456789abcdef', $chal, 'S256', '10.0.0.1');
        $this->assertStringNotContainsString('token', $start['authorization_url']);
        $this->assertSame(['status' => 'authorization_pending'], $native->token($start['device_code'], $verifier, '10.0.0.1'));

        preg_match('/code=([A-Z0-9-]+)/', $start['authorization_url'], $m);
        $this->assertNotNull($native->find($m[1]));
        $this->assertTrue($native->decide($member, $m[1], true));

        // A wrong verifier ends the attempt for good, even with the right one afterwards.
        try {
            $native->token($start['device_code'], 'x' . $verifier, '10.0.0.1');
            $this->fail('PKCE was not enforced.');
        } catch (AccessException $e) {
            $this->assertSame('pkce_mismatch', $e->errorCode);
        }

        $this->expectException(AccessException::class);
        $native->token($start['device_code'], $verifier, '10.0.0.1');
    }

    public function testNativeSignInDeliversCredentialsOnceAndWithTheState(): void
    {
        $member   = $this->member();
        $verifier = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
        $chal     = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $native   = service('nativeAuth');

        $start = $native->start('Phone', 'android', 'state-0123456789abcdef', $chal, 'S256', '10.0.0.1');
        preg_match('/code=([A-Z0-9-]+)/', $start['authorization_url'], $m);
        $native->decide($member, $m[1], true);

        $done = $native->token($start['device_code'], $verifier, '10.0.0.1');
        $this->assertSame('state-0123456789abcdef', $done['state']);
        $this->assertArrayHasKey('credentials', $done);

        $this->expectException(AccessException::class);
        $native->token($start['device_code'], $verifier, '10.0.0.1');
    }

    public function testASuspendedMemberCannotApproveANativeSignIn(): void
    {
        $member = $this->member();
        $admin  = $this->admin();
        $chal   = rtrim(strtr(base64_encode(hash('sha256', 'v', true)), '+/', '-_'), '=');
        $start  = service('nativeAuth')->start('Phone', 'android', 'state-0123456789abcdef', $chal, 'S256', '10.0.0.1');
        preg_match('/code=([A-Z0-9-]+)/', $start['authorization_url'], $m);

        service('members')->suspend((int) $admin->id, (int) $member->id);

        $this->assertFalse(service('nativeAuth')->decide($member, $m[1], true));
    }

    public function testCaptchaFailsClosedOnAWrongAnswerAndOnAnOutage(): void
    {
        service('captchaSettings')->save('6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI', '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe');
        $settings = service('captchaSettings');

        $wrong = new Captcha($settings, static fn (): array => ['success' => false]);

        try {
            $wrong->check('token', '10.0.0.1');
            $this->fail('A wrong answer passed.');
        } catch (AccessException $e) {
            $this->assertSame('captcha_failed', $e->errorCode);
        }

        $down = new Captcha($settings, static fn (): ?array => null);

        try {
            $down->check('token', '10.0.0.1');
            $this->fail('An outage let a login through.');
        } catch (AccessException $e) {
            $this->assertSame('captcha_unavailable', $e->errorCode);
            $this->assertSame(503, $e->status);
        }

        $this->expectException(AccessException::class);
        (new Captcha($settings, static fn (): array => ['success' => true]))->check('', '10.0.0.1');
    }

    public function testCaptchaV3NeedsTheRightActionAndAGoodScore(): void
    {
        $site = '6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI';
        service('captchaSettings')->save($site, '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe', false, 'v3');
        $settings = service('captchaSettings');

        $this->assertSame('recaptcha_v3', $settings->publicInfo()['provider']);

        foreach ([['score' => 0.1, 'action' => 'login'], ['score' => 0.9, 'action' => 'other'], ['score' => 0.9]] as $bad) {
            try {
                (new Captcha($settings, static fn (): array => ['success' => true] + $bad))->check('token', '10.0.0.1');
                $this->fail('A weak or misplaced v3 answer passed.');
            } catch (AccessException $e) {
                $this->assertSame('captcha_failed', $e->errorCode);
            }
        }

        (new Captcha($settings, static fn (): array => ['success' => true, 'score' => 0.9, 'action' => 'login']))->check('token', '10.0.0.1');

        service('captchaSettings')->save($site, '', false, 'v2');
        $this->assertSame('recaptcha_v2', service('captchaSettings')->publicInfo()['provider']);
        (new Captcha(service('captchaSettings'), static fn (): array => ['success' => true]))->check('token', '10.0.0.1');
    }

    public function testAnAdministratorSetsARealEmailAndItMustBeUnique(): void
    {
        $admin = $this->admin('boss', 'boss@example.test');
        $this->member('ana@example.test');

        service('members')->changeEmail((int) $admin->id, (int) $admin->id, ' New.Boss@Example.test ');
        $this->assertSame('new.boss@example.test', service('members')->realEmail((int) $admin->id));

        foreach (['not-an-email', 'ana@example.test'] as $bad) {
            try {
                service('members')->changeEmail((int) $admin->id, (int) $admin->id, $bad);
                $this->fail('A bad address was accepted.');
            } catch (AccessException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    public function testCaptchaPassesWithAGoodAnswerAndIsSkippedWhenNotConfigured(): void
    {
        service('captchaSettings')->save('6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI', '6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe');
        (new Captcha(service('captchaSettings'), static fn (): array => ['success' => true]))->check('token', '10.0.0.1');

        service('captchaSettings')->save('', '', true);
        (new Captcha(service('captchaSettings'), static fn (): never => throw new \LogicException('must not be called')))->check('', '10.0.0.1');

        $this->addToAssertionCount(1);
    }

    public function testAMailOutageGivesNoCodeAndLeavesAnAdministratorARecoveryPath(): void
    {
        $admin = $this->admin();
        $this->mail->failWith = 'connection';

        $tx = $this->startCode('boss@example.test');
        $this->assertArrayHasKey('transaction_id', $tx);
        $this->assertSame(0, $this->mail->countTo('boss@example.test'));
        $this->assertNotEmpty(service('settings')->get('Access.mailLastFailure'));

        // The host-only path: a one-time link, valid for fifteen minutes, spent by its first use.
        $url   = service('recovery')->issue($admin->username);
        $token = substr($url, strrpos($url, '/') + 1);
        $this->assertTrue(service('recovery')->isValid($token));

        $user = service('recovery')->redeem($token);
        $this->assertSame((int) $admin->id, (int) $user->id);
        $this->assertNull(service('recovery')->redeem($token));
    }

    public function testRecoveryExpiresAndIsOnlyForAdministrators(): void
    {
        $admin = $this->admin();
        $token = (static fn (string $u): string => substr($u, strrpos($u, '/') + 1))(service('recovery')->issue($admin->username));

        $this->travel(Recovery::TTL + 1);
        $this->assertFalse(service('recovery')->isValid($token));

        $member = $this->member();

        $this->expectException(AccessException::class);
        service('recovery')->issue($member->username);
    }

    public function testAMemberCannotUseAPasswordEvenIfOneIsGuessed(): void
    {
        $member = $this->member();

        $this->expectException(\Modules\Identity\Services\IdentityException::class);
        service('accessLogin')->adminPassword($member->username, self::PASSWORD, '10.0.0.1');
    }

    public function testTheSameEmailOnTwoServersIsTwoIndependentAccountsByConstruction(): void
    {
        // One database is one server: the email is unique inside it, and nothing here knows of another.
        $a = $this->member('same@example.test');
        $b = $this->member('same@example.test');

        $this->assertSame((int) $a->id, (int) $b->id);
        $this->assertSame(1, db_connect()->table('account_access')->where('email', 'same@example.test')->countAllResults());
    }
}
