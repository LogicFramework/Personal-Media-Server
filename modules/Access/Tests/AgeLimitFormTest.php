<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use Modules\Access\Services\AccessException;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Library\Services\Actor;
use Modules\Library\Services\AgeLimit;

/**
 * The highest age rating among a member's limits (PRO-05): set on the invitation and the member
 * page, refused when it is not one of the ages offered, never stored for an administrator's use,
 * and told to apps with the other limits.
 *
 * @internal
 */
final class AgeLimitFormTest extends AccessTestCase
{
    public function testAMemberHasNoAgeLimitUntilOneIsSet(): void
    {
        $member = $this->member();

        $this->assertNull(service('libraryAccess')->ageLimit(new Actor((int) $member->id, false)));
        $this->assertSame(['max_age' => null, 'allow_unrated' => true], array_intersect_key(service('members')->limitsOf((int) $member->id), ['max_age' => 0, 'allow_unrated' => 0]));
        $this->assertSame([null, true], [service('permissions')->describe((int) $member->id)['limits']['max_age'], service('permissions')->describe((int) $member->id)['limits']['unrated']]);
    }

    public function testTheMemberPageSetsAndClearsTheLimit(): void
    {
        $admin  = $this->admin();
        $member = $this->member();
        $this->actingAs($admin);

        $this->submit("admin/members/{$member->id}/limits", ['max_age' => '12', 'password' => self::PASSWORD])->assertRedirect();

        $this->assertEquals(new AgeLimit(12, false), service('libraryAccess')->ageLimit(new Actor((int) $member->id, false)));
        $this->assertSame(['max_age' => 12, 'unrated' => false], array_intersect_key(service('permissions')->describe((int) $member->id)['limits'], ['max_age' => 0, 'unrated' => 0]));
        $this->visit("admin/members/{$member->id}")->assertSee('<option value="12" selected>', null);

        $this->submit("admin/members/{$member->id}/limits", ['max_age' => '', 'allow_unrated' => '1', 'password' => self::PASSWORD]);

        $this->assertNull(service('libraryAccess')->ageLimit(new Actor((int) $member->id, false)));
    }

    public function testAnAgeThatIsNotOfferedIsRefusedAndNothingIsLifted(): void
    {
        $admin  = $this->admin();
        $member = $this->member();
        $this->actingAs($admin);
        $this->submit("admin/members/{$member->id}/limits", ['max_age' => '7', 'allow_unrated' => '1', 'password' => self::PASSWORD]);

        foreach (['11', '19', '-1', 'twelve', '012', '1e1'] as $typed) {
            $this->submit("admin/members/{$member->id}/limits", ['max_age' => $typed, 'password' => self::PASSWORD])
                ->assertSessionHas('error', lang('AccessAdmin.invite.errAge'));

            $this->assertEquals(new AgeLimit(7, true), service('libraryAccess')->ageLimit(new Actor((int) $member->id, false)), $typed);
        }

        $this->expectException(AccessException::class);
        service('members')->setLimits((int) $admin->id, (int) $member->id, ['max_age' => 11], null);
    }

    public function testAnInvitationCarriesTheLimitToTheNewMember(): void
    {
        $this->actingAs($this->admin());
        $form = ['kind' => 'link', 'access' => 'all', 'expiry' => '7d', 'uses' => '1', 'max_age' => '99'];

        $this->submit('admin/invitations/review', $form)->assertSee(lang('AccessAdmin.invite.errAge'));

        $review = $this->submit('admin/invitations/review', ['max_age' => '10'] + $form);
        $review->assertSee(lang('AccessAdmin.review.age', ['10']));
        $review->assertSee(lang('AccessAdmin.review.unratedOff'));
        $review->assertSee('name="max_age" value="10"', null);

        $created = $this->submit('admin/invitations', ['max_age' => '10', 'password' => self::PASSWORD] + $form);
        $created->assertStatus(200);
        preg_match('~/invite/([A-Za-z0-9_-]+)~', html_entity_decode((string) $created->response()->getBody(), ENT_QUOTES | ENT_HTML5), $link);

        // The requests above took the captured mail away with the other services.
        $this->configureMail();
        $answer = service('loginChallenges')->start('kid@example.test', 'invitation', $link[1] ?? '', ['kind' => 'browser'], '10.0.0.1', 'en');
        $user   = service('loginChallenges')->verify($answer['transaction_id'], (string) $this->mail->lastCode('kid@example.test'))['user'];

        $this->assertEquals(new AgeLimit(10, false), service('libraryAccess')->ageLimit(new Actor((int) $user->id, false)));
    }

    public function testAdministratorsAreNeverLimited(): void
    {
        $admin = $this->admin();
        db_connect()->table('account_access')->where('user_id', (int) $admin->id)->update(['max_age' => 0, 'allow_unrated' => 0]);

        $this->assertNull(service('libraryAccess')->ageLimit(new Actor((int) $admin->id, true)));
        $this->assertNull(service('permissions')->describe((int) $admin->id)['limits']['max_age']);
    }
}
