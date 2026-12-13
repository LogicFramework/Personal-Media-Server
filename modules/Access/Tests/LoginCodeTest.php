<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\I18n\Time;
use Modules\Access\Services\AccessException;
use Modules\Access\Tests\Support\AccessTestCase;

final class LoginCodeTest extends AccessTestCase
{
    public function testAnAdministratorWithAVerifiedEmailGetsACodeAndSignsIn(): void
    {
        $admin = $this->admin();
        $tx    = $this->startCode('boss@example.test');

        $this->assertSame(1, $this->mail->countTo('boss@example.test'));
        $code = (string) $this->mail->lastCode('boss@example.test');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $result = service('loginChallenges')->verify($tx['transaction_id'], $code);
        $this->assertSame((int) $admin->id, (int) $result['user']->id);
    }

    public function testAnUnknownAddressGetsTheSameAnswerAndNoMessage(): void
    {
        $this->admin();
        $known   = $this->startCode('boss@example.test');
        $unknown = $this->startCode('stranger@example.test');

        $this->assertSame(array_keys($known), array_keys($unknown));
        $this->assertSame($known['expires_in'], $unknown['expires_in']);
        $this->assertSame(0, $this->mail->countTo('stranger@example.test'));
    }

    public function testCorrectingAnAddressMovesSignInAndKillsTheOldCode(): void
    {
        $admin  = $this->admin();
        $member = $this->member('wrong@example.test');
        $tx     = $this->startCode('wrong@example.test');
        $code   = (string) $this->mail->lastCode('wrong@example.test');

        service('members')->changeEmail((int) $admin->id, (int) $member->id, 'Right@Example.test');

        $this->assertNull(service('members')->byEmail('wrong@example.test'));
        $this->assertSame((int) $member->id, (int) service('members')->byEmail('right@example.test')['user_id']);

        try {
            service('loginChallenges')->verify($tx['transaction_id'], $code);
            $this->fail('A code sent to the old address still worked.');
        } catch (AccessException) {
            $this->addToAssertionCount(1);
        }

        $fresh = $this->startCode('right@example.test');
        $result = service('loginChallenges')->verify($fresh['transaction_id'], (string) $this->mail->lastCode('right@example.test'));
        $this->assertSame((int) $member->id, (int) $result['user']->id);
    }

    public function testACodeIsSingleUse(): void
    {
        $this->admin();
        $tx   = $this->startCode('boss@example.test');
        $code = (string) $this->mail->lastCode('boss@example.test');

        service('loginChallenges')->verify($tx['transaction_id'], $code);

        $this->expectException(AccessException::class);
        service('loginChallenges')->verify($tx['transaction_id'], $code);
    }

    public function testFiveWrongGuessesEndTheTransactionEvenForTheRightCode(): void
    {
        $this->admin();
        $tx   = $this->startCode('boss@example.test');
        $code = (string) $this->mail->lastCode('boss@example.test');
        $wrong = $code === '000000' ? '000001' : '000000';

        for ($i = 1; $i <= 5; $i++) {
            try {
                service('loginChallenges')->verify($tx['transaction_id'], $wrong);
                $this->fail('A wrong code was accepted.');
            } catch (AccessException $e) {
                $this->assertSame('invalid_code', $e->errorCode);
                $this->assertSame(5 - $i, $e->extra['attempts_left']);
            }
        }

        try {
            service('loginChallenges')->verify($tx['transaction_id'], $code);
            $this->fail('The transaction should be over.');
        } catch (AccessException $e) {
            $this->assertSame('transaction_expired', $e->errorCode);
        }
    }

    public function testACodeWorksUntilFifteenMinutesAndNotAfter(): void
    {
        $this->admin();
        $tx   = $this->startCode('boss@example.test');
        $code = (string) $this->mail->lastCode('boss@example.test');

        $this->travel(899);
        $this->assertSame(1, (int) (service('loginChallenges')->verify($tx['transaction_id'], $code)['user']->id > 0));

        $tx2   = $this->startCode('boss@example.test');
        $code2 = (string) $this->mail->lastCode('boss@example.test');
        $this->travel(900);

        $this->expectException(AccessException::class);
        service('loginChallenges')->verify($tx2['transaction_id'], $code2);
    }

    public function testResendNeedsSixtySecondsAndReplacesTheOldCode(): void
    {
        $this->admin();
        $tx  = $this->startCode('boss@example.test');
        $old = (string) $this->mail->lastCode('boss@example.test');

        try {
            service('loginChallenges')->resend($tx['transaction_id'], '10.0.0.1', 'en');
            $this->fail('A resend after 0 seconds was allowed.');
        } catch (AccessException $e) {
            $this->assertSame('too_many_attempts', $e->errorCode);
            $this->assertSame(60, $e->retryAfter);
        }

        $this->travel(59);
        try {
            service('loginChallenges')->resend($tx['transaction_id'], '10.0.0.1', 'en');
            $this->fail('A resend after 59 seconds was allowed.');
        } catch (AccessException $e) {
            $this->assertSame(1, $e->retryAfter);
        }

        $this->travel(1);
        service('loginChallenges')->resend($tx['transaction_id'], '10.0.0.1', 'en');
        $new = (string) $this->mail->lastCode('boss@example.test');

        if ($new !== $old) {
            try {
                service('loginChallenges')->verify($tx['transaction_id'], $old);
                $this->fail('The replaced code still worked.');
            } catch (AccessException $e) {
                $this->assertSame('invalid_code', $e->errorCode);
            }
        }

        $this->assertGreaterThan(0, (int) service('loginChallenges')->verify($tx['transaction_id'], $new)['user']->id);
    }

    public function testCodesKeepLeadingZeros(): void
    {
        $this->admin();
        $seen = false;

        for ($i = 0; $i < 400 && ! $seen; $i++) {
            $this->travel(1000);
            $this->startCode('boss@example.test');
            $code = (string) $this->mail->lastCode('boss@example.test');
            $this->assertSame(6, strlen($code));
            $seen = str_starts_with($code, '0');
            service('cache')->clean();
        }

        $this->assertTrue($seen, 'No code with a leading zero in 400 tries (probability about 1e-18 if codes are uniform).');
    }

    public function testMailThatIsNotConfiguredFailsForEveryone(): void
    {
        $this->admin();
        service('settings')->forget('Access.mailhost');
        $this->freshServices();
        \Config\Services::injectMock('mailTransport', $this->mail);

        try {
            $this->startCode('boss@example.test');
            $this->fail('A code was started without mail.');
        } catch (AccessException $e) {
            $this->assertSame('mail_not_configured', $e->errorCode);
            $this->assertSame(503, $e->status);
        }
    }

    public function testAMailTransportFailureDoesNotRevealTheAddress(): void
    {
        $this->admin();
        $this->mail->failWith = 'connection';

        $tx = $this->startCode('boss@example.test');

        $this->assertSame('email_code', $tx['method']);
        $this->assertStringStartsWith('connection|', (string) service('settings')->get('Access.mailLastFailure'));
    }
}
