<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Interface language, navigation and the design preview.
 *
 * @internal
 */
final class InterfaceTest extends IdentityTestCase
{
    public function testSectionsAndPreviewNeedASignedInAccount(): void
    {
        config(Pms::class)->uiPreview = true;

        foreach (['movies', 'shows', 'search', 'my-list', 'preview', 'preview/movies', 'preview/titles/meridian'] as $path) {
            $this->visit($path)->assertRedirectTo(site_url('login'));
        }
    }

    public function testNavigationLeadsToPagesThatExist(): void
    {
        $this->signInWithProfile();

        foreach (['/', 'movies', 'shows', 'search', 'my-list'] as $path) {
            $this->visit($path)->assertStatus(200);
        }
    }

    public function testPreviewDoesNotExistUnlessSwitchedOn(): void
    {
        $this->signInWithProfile();
        config(Pms::class)->uiPreview = false;

        $this->expectException(PageNotFoundException::class);
        $this->visit('preview');
    }

    public function testPreviewPagesRenderAndFiltersApply(): void
    {
        $this->signInWithProfile();
        config(Pms::class)->uiPreview = true;

        $this->visit('preview')->assertSee('The Quiet Orchard');
        $this->visit('preview/titles/meridian')->assertSee('Meridian');

        $body  = (string) $this->send('GET', 'preview/movies', ['q' => 'harbor'])->response()->getBody();
        $found = substr($body, (int) strpos($body, 'id="results"'), (int) strpos($body, 'pms-dock') - (int) strpos($body, 'id="results"'));

        $this->assertStringContainsString('Glass Harbor', $found);
        $this->assertStringNotContainsString('Meridian', $found);
    }

    public function testSurpriseMeOpensAnUnwatchedMatch(): void
    {
        $this->signInWithProfile();
        config(Pms::class)->uiPreview = true;

        // Of the action titles only Second Sun is unwatched.
        $this->send('GET', 'preview/movies', ['genre' => 'action', 'surprise' => '1'])
            ->assertRedirectTo(site_url('preview/titles/second-sun'));
    }

    public function testAnEmptyHomeGuidesAnAdministratorOnly(): void
    {
        $admin   = $this->createAccount('boss', AccountService::ROLE_ADMIN);
        $profile = $this->createProfile($admin, 'Boss');
        $this->actingAs($admin);
        $this->submit("profiles/{$profile->id}/select");

        $home = $this->visit('/');
        $home->assertSee(lang('Browse.home.setup.title'));
        $home->assertSee('/libraries/new');

        [$member, $memberProfile] = $this->memberWithProfile();
        $this->actingAs($member);
        $this->submit("profiles/{$memberProfile->id}/select");

        $page = (string) $this->visit('/')->response()->getBody();
        $this->assertStringNotContainsString(lang('Browse.home.setup.title'), $page);
        $this->assertStringContainsString(lang('Browse.home.empty'), $page);
    }

    public function testTheProfileLanguageWinsOverTheBrowser(): void
    {
        [$account, $profile] = $this->signInWithProfile();

        $this->submit("profiles/{$profile->id}", ['name' => 'Maya', 'avatar' => 'fox', 'locale' => 'ro']);
        $page = (string) $this->visit('movies')->response()->getBody();

        $this->assertStringContainsString('lang="ro"', $page);
        $this->assertStringContainsString('Seriale', $page);
        $this->assertSame('ro', service('profiles')->get($account, $profile->id)->locale);
    }

    public function testAnUnsupportedLanguageIsRefused(): void
    {
        [$account, $profile] = $this->signInWithProfile();

        $response = $this->api('PATCH', "api/v1/profiles/{$profile->id}", ['locale' => '../en']);

        $response->assertStatus(422);
        $this->assertArrayHasKey('locale', $this->json($response)['errors']);
        $this->assertSame('en', service('profiles')->get($account, $profile->id)->locale);
    }

    public function testEveryInterfaceStringExistsInRomanian(): void
    {
        foreach ([APPPATH . 'Language', ROOTPATH . 'modules/Identity/Language', ROOTPATH . 'modules/Library/Language', ROOTPATH . 'modules/Playback/Language', ROOTPATH . 'modules/Browse/Language', ROOTPATH . 'modules/Admin/Language', ROOTPATH . 'modules/Catalog/Language', ROOTPATH . 'modules/Metadata/Language'] as $directory) {
            foreach (glob($directory . '/en/*.php') as $english) {
                $strings = require $english;

                // The validation file holds no strings of its own.
                if ($strings === []) {
                    continue;
                }

                $romanian = $directory . '/ro/' . basename($english);
                $this->assertFileExists($romanian);
                $this->assertSame($this->keys($strings), $this->keys(require $romanian), $romanian);
            }
        }
    }

    /**
     * @return array{User, Profile}
     */
    private function signInWithProfile(): array
    {
        $account = $this->createAccount('member');
        $profile = $this->createProfile($account, 'Maya');
        $this->actingAs($account);
        $this->submit("profiles/{$profile->id}/select");

        return [$account, $profile];
    }

    /**
     * @return array{User, Profile}
     */
    private function memberWithProfile(): array
    {
        $account = $this->createAccount('viewer');

        return [$account, $this->createProfile($account, 'Viewer')];
    }

    /**
     * @param array<string, mixed> $strings
     *
     * @return list<string>
     */
    private function keys(array $strings, string $prefix = ''): array
    {
        $keys = [];

        foreach ($strings as $key => $value) {
            $keys = [...$keys, ...(is_array($value) ? $this->keys($value, $prefix . $key . '.') : [$prefix . $key])];
        }

        sort($keys);

        return $keys;
    }
}
