<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use Modules\Identity\Services\Proof;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Managing profiles and the active profile of a session.
 *
 * @internal
 */
final class ProfileTest extends IdentityTestCase
{
    public function testCreatesAProfileThroughTheFormAndStoresOnlyAPinHash(): void
    {
        $account = $this->createAccount('member');
        $this->actingAs($account);

        $this->submit('profiles', ['name' => '  Maya ', 'avatar' => 'owl', 'pin' => '4821']);

        [$profile] = service('profiles')->list($account);
        $this->assertSame('Maya', $profile->name);
        $this->assertTrue(password_verify('4821', (string) $profile->pinHash));

        $list = $this->visit('api/v1/profiles');
        $this->assertTrue($this->json($list)['data'][0]['has_pin']);
        $this->assertStringNotContainsString('argon', (string) $list->response()->getBody());
    }

    public function testValidatesNameAvatarAndPin(): void
    {
        $account = $this->createAccount('member');
        $this->createProfile($account, 'Maya');
        $this->actingAs($account);

        $cases = [
            ['name', ['name' => '', 'avatar' => 'fox']],
            ['name', ['name' => 'maya', 'avatar' => 'fox']],
            ['name', ['name' => str_repeat('x', 31), 'avatar' => 'fox']],
            ['avatar', ['name' => 'Ada', 'avatar' => '../../etc/passwd']],
            ['pin', ['name' => 'Ada', 'avatar' => 'fox', 'pin' => '123']],
            ['pin', ['name' => 'Ada', 'avatar' => 'fox', 'pin' => '123456789']],
            ['pin', ['name' => 'Ada', 'avatar' => 'fox', 'pin' => 'abcd']],
        ];

        foreach ($cases as [$field, $input]) {
            $response = $this->api('POST', 'api/v1/profiles', $input);

            $response->assertStatus(422);
            $this->assertArrayHasKey($field, $this->json($response)['errors']);
        }

        $this->assertCount(1, service('profiles')->list($account));
    }

    public function testNamesAreEscapedOnPages(): void
    {
        $account = $this->createAccount('member');
        $this->createProfile($account, '<img src=x>');
        $this->actingAs($account);

        $body = (string) $this->visit('profiles')->response()->getBody();

        $this->assertStringNotContainsString('<img src=x>', $body);
        $this->assertStringContainsString('&lt;img src=x&gt;', $body);
    }

    public function testTheHomePageNeedsAProfile(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya');
        $this->actingAs($account);

        $this->assertStringEndsWith('/profiles', (string) $this->visit('/')->getRedirectUrl());

        $this->submit("profiles/{$profile->id}/select");

        $this->visit('/')->assertStatus(200);
        $this->assertSame('Maya', $this->json($this->visit('api/v1/me'))['profile']['name']);
    }

    public function testAProtectedProfileNeedsItsPin(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya', '4821');
        $this->actingAs($account);
        $select = "api/v1/profiles/{$profile->id}/select";

        $this->assertSame('pin_required', $this->json($this->api('POST', $select))['code']);
        $this->assertSame('invalid_pin', $this->json($this->api('POST', $select, ['pin' => '0000']))['code']);
        $this->assertNull($this->json($this->visit('api/v1/me'))['profile']);

        $this->api('POST', $select, ['pin' => '4821'])->assertStatus(200);
        $this->assertSame($profile->id, $this->json($this->visit('api/v1/me'))['profile']['id']);
    }

    public function testAProtectedProfileAsksForThePinAgainAfterInactivity(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya', '4821');
        $this->actingAs($account);
        $this->submit("profiles/{$profile->id}/select", ['pin' => '4821']);

        $this->travel(config('Identity')->profileIdleSeconds - 60);
        $this->visit('/')->assertStatus(200);

        $this->travel(config('Identity')->profileIdleSeconds + 1);
        $this->assertStringEndsWith('/profiles', (string) $this->visit('/')->getRedirectUrl());
    }

    public function testAddingAPinElsewhereLocksSessionsThatUseTheProfile(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya');
        $this->actingAs($account);
        $this->submit("profiles/{$profile->id}/select");

        service('profiles')->update($account, $profile->id, ['pin' => '4821'], new Proof());

        $this->assertStringEndsWith('/profiles', (string) $this->visit('/')->getRedirectUrl());
    }

    public function testChangingOrRemovingAPinNeedsThePinOrTheAccountPassword(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya', '4821');
        $this->actingAs($account);
        $path = "api/v1/profiles/{$profile->id}";

        $this->api('PATCH', $path, ['pin' => null])->assertStatus(403);
        $this->api('PATCH', $path, ['pin' => '1111', 'current_pin' => '0000'])->assertStatus(403);
        $this->api('PATCH', $path, ['name' => 'Renamed', 'password' => 'wrong-password'])->assertStatus(403);
        $this->api('DELETE', $path)->assertStatus(403);
        $this->assertSame($profile->pinHash, service('profiles')->get($account, $profile->id)->pinHash);

        $this->api('PATCH', $path, ['pin' => '1111', 'current_pin' => '4821'])->assertStatus(200);
        $removed = $this->api('PATCH', $path, ['pin' => null, 'password' => self::PASSWORD]);
        $this->assertFalse($this->json($removed)['has_pin']);

        $this->api('DELETE', $path)->assertStatus(204);
        $this->assertSame([], service('profiles')->list($account));
    }

    public function testEditingWithAnEmptyPinFieldKeepsThePin(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya', '4821');
        $this->actingAs($account);

        $this->submit("profiles/{$profile->id}", ['name' => 'Mia', 'avatar' => 'cat', 'pin' => '', 'current_pin' => '4821']);

        $saved = service('profiles')->get($account, $profile->id);
        $this->assertSame(['Mia', 'cat', $profile->pinHash], [$saved->name, $saved->avatar, $saved->pinHash]);
    }

    public function testTheRememberCookieCanBeSentOverTheConnectionInUse(): void
    {
        $account = $this->createAccount('member');
        $open    = $this->createProfile($account, 'Open');
        $locked  = $this->createProfile($account, 'Locked', '4821');
        $this->actingAs($account);

        // Tests use plain HTTP, where the framework throws on sending a Secure cookie.
        $cookie = $this->submit("profiles/{$open->id}/select")->response()->getCookie('pms_profile');
        $this->assertSame([(string) $open->id, false, true], [$cookie->getValue(), $cookie->isSecure(), $cookie->isHTTPOnly()]);

        $cleared = $this->submit("profiles/{$locked->id}/select", ['pin' => '4821'])->response()->getCookie('pms_profile');
        $this->assertSame(['', false], [$cleared->getValue(), $cleared->isSecure()]);
    }

    public function testADeviceRemembersOnlyAProfileWithoutPin(): void
    {
        $account = $this->createAccount('member');
        $open    = $this->createProfile($account, 'Open');
        $locked  = $this->createProfile($account, 'Locked', '4821');
        $this->actingAs($account);

        service('superglobals')->setCookieArray(['pms_profile' => (string) $locked->id]);
        $this->assertStringEndsWith('/profiles', (string) $this->visit('/')->getRedirectUrl());

        service('superglobals')->setCookieArray(['pms_profile' => (string) $open->id]);
        $this->visit('/')->assertStatus(200);
    }

    public function testTheFormStoresThePlaybackAndViewPreferences(): void
    {
        $account = $this->createAccount('member');
        $this->actingAs($account);

        $this->submit('profiles', ['name' => 'Maya', 'avatar' => 'owl']);
        [$profile] = service('profiles')->list($account);

        // What a profile has without choosing.
        $this->assertSame([null, null, 'off', 'grid', true], $this->preferencesOf($account, $profile->id));

        $chosen = [
            'name'                    => 'Maya',
            'avatar'                  => 'owl',
            'preferred_audio_lang'    => 'ro',
            'preferred_subtitle_lang' => 'en',
            'subtitle_mode'           => 'forced',
            'view_mode'               => 'list',
            'autoplay_next'           => '0',
        ];
        $this->submit("profiles/{$profile->id}", $chosen);

        $this->assertSame(['ro', 'en', 'forced', 'list', false], $this->preferencesOf($account, $profile->id));
        $body = (string) $this->visit("profiles/{$profile->id}/edit")->response()->getBody();
        $this->assertMatchesRegularExpression('/value="forced" selected/', $body);
        $this->assertDoesNotMatchRegularExpression('/id="autoplay_next"[^>]*checked/', $body);

        $this->submit("profiles/{$profile->id}", ['preferred_audio_lang' => '', 'autoplay_next' => '1'] + $chosen);
        $this->assertSame([null, 'en', 'forced', 'list', true], $this->preferencesOf($account, $profile->id));
    }

    public function testTheApiChangesPreferencesAndRefusesUnknownValues(): void
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya');
        $this->actingAs($account);

        $saved = $this->api('PATCH', 'api/v1/profiles/' . $profile->id, [
            'preferred_audio_lang' => 'pt-BR', 'subtitle_mode' => 'always', 'view_mode' => 'list', 'autoplay_next' => false,
        ]);
        $saved->assertStatus(200);
        $this->assertSame(['pt-BR', null, 'always', 'list', false], $this->preferencesOf($account, $profile->id));

        foreach (
            [
            'preferred_audio_lang' => 'klingon',
            'subtitle_mode'        => 'sometimes',
            'view_mode'            => 'table',
            'autoplay_next'        => 'perhaps',
            ] as $field => $value
        ) {
            $response = $this->api('PATCH', 'api/v1/profiles/' . $profile->id, [$field => $value]);

            $response->assertStatus(422);
            $this->assertArrayHasKey($field, $this->json($response)['errors']);
        }

        $this->assertSame(['pt-BR', null, 'always', 'list', false], $this->preferencesOf($account, $profile->id));
    }

    /** @return list<mixed> */
    private function preferencesOf(\CodeIgniter\Shield\Entities\User $account, int $id): array
    {
        $profile = service('profiles')->get($account, $id);

        return [$profile->preferredAudioLang, $profile->preferredSubtitleLang, $profile->subtitleMode, $profile->viewMode, $profile->autoplayNext];
    }
}
