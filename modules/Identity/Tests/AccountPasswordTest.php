<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use Config\Services;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * An account changes its own password (SECURITY: sessions and playback grants).
 *
 * @internal
 */
final class AccountPasswordTest extends SessionTestCase
{
    private const NEXT = 'another-Harbour-93';

    protected function freshServices(): void
    {
        parent::freshServices();

        // It keeps the "sessions ended" time of the previous test's database.
        Services::resetSingle('settings');
    }

    public function testTheAccountPageIsReachedFromTheMenuAndNeedsASignIn(): void
    {
        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());
        $this->assertStringEndsWith('/login', (string) $this->submit('account/password', $this->form())->getRedirectUrl());

        $this->watchAs($this->admin);
        $body = (string) $this->visit('account')->response()->getBody();

        $this->assertStringContainsString('action="/account/password"', $body);
        $this->assertStringContainsString('href="/account"', $body);
    }

    public function testMembersHaveNoPasswordToChange(): void
    {
        $this->watchAs($this->ana);
        $hash = auth()->getProvider()->findById((int) $this->ana->id)->getPasswordHash();

        $this->assertStringNotContainsString('action="/account/password"', (string) $this->visit('account')->response()->getBody());

        $this->submit('account/password', $this->form());

        $this->assertSame(lang('Identity.account.noPassword'), $this->session['error']);
        $this->assertSame($hash, auth()->getProvider()->findById((int) $this->ana->id)->getPasswordHash());
        $this->dontSeeInDatabase('audit_events', ['event' => 'account.password_changed']);
    }

    public function testTheChangeEndsOtherSessionsAndPlaybackButKeepsThisOne(): void
    {
        $file = $this->mediaFile('Movie.mp4');
        $this->watchAs($this->admin);
        $other   = $this->session;
        $session = $this->started($file);
        $this->travel(5);
        $this->watchAs($this->admin);

        $response = $this->submit('account/password', $this->form());

        $this->assertStringEndsWith('/account', (string) $response->getRedirectUrl());
        $this->assertSame(lang('Identity.account.passwordChanged'), $this->session['message']);
        $this->assertTrue(service('passwords')->verify(self::NEXT, (string) $this->hashOfAdmin()));
        $this->assertStringNotContainsString(self::NEXT, serialize($this->session));
        $this->visit('account')->assertStatus(200);

        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertRefused($session['url']);
        $this->seeInDatabase('audit_events', ['event' => 'account.password_changed', 'user_id' => $this->admin->id]);

        $this->session = $other;
        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());
    }

    public function testNothingChangesWithoutTheCurrentPasswordOrWithABadNewOne(): void
    {
        $this->watchAs($this->admin);
        $hash = $this->hashOfAdmin();

        foreach (
            [
            ['current_password' => 'wrong-password'],
            ['new_password' => 'short', 'new_password_again' => 'short'],
            ['new_password_again' => 'something-Else-55'],
            ] as $wrong
        ) {
            $this->submit('account/password', $wrong + $this->form());

            $this->assertNotSame('', $this->session['error'] ?? '');
            $this->assertSame($hash, $this->hashOfAdmin());
        }

        $this->dontSeeInDatabase('audit_events', ['event' => 'account.password_changed']);
    }

    public function testGuessingTheCurrentPasswordIsThrottled(): void
    {
        $this->watchAs($this->admin);
        $hash = $this->hashOfAdmin();

        for ($i = 0; $i < config('Identity')->attemptsPerUsername; $i++) {
            $this->submit('account/password', ['current_password' => 'wrong-password'] + $this->form());
        }

        $this->submit('account/password', $this->form());

        $this->assertSame($hash, $this->hashOfAdmin());
    }

    private function hashOfAdmin(): ?string
    {
        return auth()->getProvider()->findById((int) $this->admin->id)->getPasswordHash();
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return ['current_password' => self::PASSWORD, 'new_password' => self::NEXT, 'new_password_again' => self::NEXT];
    }
}
