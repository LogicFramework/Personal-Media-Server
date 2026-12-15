<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use Closure;
use Config\Services;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\AfterResponse;
use Modules\Access\Services\MailFailure;
use Modules\Access\Services\Members;
use Modules\Access\Services\SmtpTransport;
use Modules\Access\Tests\Support\AccessTestCase;

/**
 * Regressions of the security review: sign-in mail timing and limits, pruning of anonymous rows,
 * addresses a mail library reads differently, the approval page and the password before invitations.
 *
 * @internal
 */
final class SecurityFindingsTest extends AccessTestCase
{
    /** The answer must not wait for SMTP, or its duration would tell which addresses have an account. */
    public function testTheCodeIsMailedOnlyAfterTheResponse(): void
    {
        $this->admin();
        $later = [];
        Services::injectMock('afterResponse', new AfterResponse(static function (Closure $run) use (&$later): void {
            $later[] = $run;
        }));
        Services::resetSingle('loginChallenges');

        try {
            $tx = $this->startCode('boss@example.test');

            $this->assertSame(0, $this->mail->countTo('boss@example.test'));
            $this->assertCount(1, $later);

            $later[0]();

            $code = (string) $this->mail->lastCode('boss@example.test');
            $this->assertGreaterThan(0, (int) service('loginChallenges')->verify($tx['transaction_id'], $code)['user']->id);
        } finally {
            Services::resetSingle('afterResponse');
            Services::resetSingle('loginChallenges');
        }
    }

    public function testExpiredCodeRequestsAreRemoved(): void
    {
        $this->startCode('one@example.test');
        $this->startCode('two@example.test');
        $this->travel(901);
        $this->startCode('three@example.test');

        $this->assertSame(1, $this->db->table('login_challenges')->countAllResults());
    }

    public function testAnUnknownPlatformIsNotStoredAtAnyLength(): void
    {
        $this->startCode('one@example.test', client: ['kind' => 'app', 'name' => 'x', 'platform' => str_repeat('p', 5000)]);

        $this->assertLessThanOrEqual(32, strlen((string) $this->db->table('login_challenges')->get()->getRow()->client_platform));
    }

    public function testOneSourceCannotUseUpTheCodeRequestsOfAnAddress(): void
    {
        $this->assertSame(8, $this->requestsUntilRefused('victim@example.test', static fn (int $i): string => '2001:db8:1:1::' . dechex($i + 1)));

        $answer = service('loginChallenges')->start('victim@example.test', 'login', null, ['kind' => 'browser'], '10.0.0.1', 'en');

        $this->assertSame('email_code', $answer['method']);
    }

    public function testManySourcesStillMeetALimitPerAddress(): void
    {
        $this->assertSame(24, $this->requestsUntilRefused('victim@example.test', static fn (int $i): string => '10.1.' . $i . '.1'));
    }

    public function testExpiredNativeRequestsAreRemoved(): void
    {
        $this->startNative('10.0.0.1');
        $this->travel(601);
        $this->startNative('10.0.0.2');

        $this->assertSame(1, $this->db->table('native_authorizations')->countAllResults());
    }

    public function testAHundredPendingRequestsDoNotBlockEveryoneElse(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->startNative('10.2.' . $i . '.1');
        }

        $this->assertArrayHasKey('device_code', $this->startNative('10.0.0.1'));
    }

    public function testOneIpv6NetworkSharesTheNativeStartLimit(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->startNative('2001:db8:2:2::' . $i);
        }

        $this->expectException(AccessException::class);
        $this->startNative('2001:db8:2:2::99');
    }

    public function testTheApprovalPageSaysWhereAndWhenTheRequestCameFrom(): void
    {
        $member = $this->member();
        $start  = $this->startNative('203.0.113.77');
        $this->travel(180);
        $this->actingAs($member);

        preg_match('/code=([A-Z0-9-]+)/', $start['authorization_url'], $m);
        $response = $this->send('GET', 'app-signin?code=' . $m[1]);

        $response->assertStatus(200);
        $body = (string) $response->response()->getBody();
        $this->assertStringContainsString('203.0.113.77', $body);
        $this->assertStringContainsString('3 minutes ago', $body);
    }

    public function testAnAddressAMailLibraryWouldSplitIsRefused(): void
    {
        foreach (['"<a@evil.test>,<b@evil.test>"@example.com', '"<a@evil.test>"@example.com', '"a,b"@example.com', '"a b"@example.com', 'a@[192.0.2.1]'] as $email) {
            $this->assertNull(Members::normalizeEmail($email), $email);
        }

        $this->assertSame("o'brien+tv@example.com", Members::normalizeEmail(" O'Brien+TV@Example.com "));
    }

    public function testTheTransportRefusesARecipientThatIsNotOneAddress(): void
    {
        try {
            (new SmtpTransport(service('mailSettings')))->send('a@example.test,b@example.test', 's', 't', 'h');
            $this->fail('A list of recipients was accepted.');
        } catch (MailFailure $e) {
            $this->assertSame('recipient', $e->category);
        }
    }

    public function testCreatingAnInvitationAsksForThePassword(): void
    {
        $this->actingAs($this->admin());
        $form = ['kind' => 'link', 'access' => 'all', 'expiry' => '7d', 'uses' => '1'];

        $this->submit('admin/invitations', $form);
        $this->seeNumRecords(0, 'invitations', []);

        $this->submit('admin/invitations', $form + ['password' => 'not the password']);
        $this->seeNumRecords(0, 'invitations', []);

        $this->submit('admin/invitations', $form + ['password' => self::PASSWORD])->assertStatus(200);
        $this->seeNumRecords(1, 'invitations', []);
    }

    public function testSendingAnInvitationAgainAsksForThePassword(): void
    {
        $admin = $this->admin();
        $made  = service('invitations')->create((int) $admin->id, ['kind' => 'email', 'email' => 'new@example.test', 'scopes' => [['scope' => 'all']]]);
        $id    = (int) service('invitations')->byToken($made['token'])['id'];
        $this->actingAs($admin);

        $this->submit('admin/invitations/' . $id . '/resend')->assertStatus(302);

        $this->assertNotNull(service('invitations')->usable($made['token']), 'The link was replaced without the password.');
    }

    /** @param Closure(int): string $address */
    private function requestsUntilRefused(string $email, Closure $address): int
    {
        for ($i = 0; $i < 60; $i++) {
            try {
                service('loginChallenges')->start($email, 'login', null, ['kind' => 'browser'], $address($i), 'en');
            } catch (AccessException) {
                return $i;
            }
        }

        return $i;
    }

    /** @return array<string, mixed> */
    private function startNative(string $address): array
    {
        return service('nativeAuth')->start('Phone', 'android', 'state-0123456789abcdef', str_repeat('c', 43), 'S256', $address);
    }
}
