<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use App\Support\Demo;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Identity\Services\AccountService;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;

/**
 * The pages of the public demo: a banner on each, nothing about the host, and nothing
 * about other visitors, who all share one account. With the demo off they are as before.
 *
 * @internal
 */
final class DemoInterfaceTest extends ApiTestCase
{
    /** A device and a session as strangers would leave them behind. */
    private const DEVICE = 'Rude device name';
    private const BROWSER_NAME = 'Rude browser name';

    private User $visitors;

    private bool $demoBefore = false;

    private string $passwordBefore = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->demoBefore     = config(Pms::class)->demo;
        $this->passwordBefore = config(Pms::class)->demoPassword;

        $this->visitors = service('accounts')->create(Demo::USERNAME, self::PASSWORD, AccountService::ROLE_ADMIN, null, 'demo@example.test');
        $this->profiles[(int) $this->visitors->id] = $this->createProfile($this->visitors, 'Visitor');

        config(Pms::class)->demoPassword = self::PASSWORD;
        config(Pms::class)->demo         = true;
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demo         = $this->demoBefore;
        config(Pms::class)->demoPassword = $this->passwordBefore;

        parent::tearDown();
    }

    public function testEveryPageCarriesTheBanner(): void
    {
        $this->assertBanner($this->page('login?enter=1'));

        $this->watchAs($this->visitors);

        foreach (['/', 'admin', 'account'] as $path) {
            $this->assertBanner($this->page($path));
        }
    }

    public function testNoServerCanBeAddedInTheDemo(): void
    {
        $this->watchAs($this->visitors);

        $page = $this->page('servers');
        $this->assertStringContainsString('<fieldset disabled>', $page);
        $this->assertStringContainsString(esc(lang('App.demo.refused')), $page);

        config(Pms::class)->demo = false;
        $this->assertStringNotContainsString('<fieldset disabled>', $this->page('servers'));
    }

    public function testWithTheDemoOffThereIsNoBanner(): void
    {
        config(Pms::class)->demo = false;

        $pages = [$this->page('login/password')];
        $this->watchAs($this->visitors);
        $pages[] = $this->page('/');
        $pages[] = $this->page('admin');

        foreach ($pages as $page) {
            $this->assertStringNotContainsString('data-demo', $page);
            $this->assertStringNotContainsString(Demo::CREDITS_URL, $page);
        }
    }

    public function testThePasswordPageSaysNothingOfEmailCodes(): void
    {
        $this->assertStringNotContainsString(esc(lang('Access.login.passwordIntro')), $this->page('login?enter=1'));

        config(Pms::class)->demo = false;

        $this->assertStringContainsString(esc(lang('Access.login.passwordIntro')), $this->page('login/password'));
    }

    public function testTheAccountPageShowsNoEmailSessionsOrDevices(): void
    {
        $this->strangers();

        $page = $this->page('account');

        foreach (['demo@example.test', self::DEVICE, self::BROWSER_NAME, '/account/sessions/', '/account/devices/'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }

        $this->assertStringContainsString(esc(lang('App.demo.notShown')), $page);

        config(Pms::class)->demo = false;
        $page                    = $this->page('account');

        foreach (['demo@example.test', self::DEVICE, self::BROWSER_NAME, '/account/sessions/'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    public function testThePageOfAnAccountShowsNoEmailOrDevices(): void
    {
        $this->strangers();
        $path = 'admin/users/' . $this->visitors->id;
        $api  = 'api/v1/' . $path;

        $page = $this->page($path);
        $this->assertStringNotContainsString('demo@example.test', $page);
        $this->assertStringNotContainsString(self::DEVICE, $page);
        $token = $this->device($this->admin, 'android');
        $this->assertSame([], $this->json($this->bearer($token, 'GET', $api))['devices']);

        config(Pms::class)->demo = false;

        $this->assertStringContainsString(self::DEVICE, $this->page($path));
        $this->assertSame([self::DEVICE], array_column($this->json($this->bearer($token, 'GET', $api))['devices'], 'name'));
    }

    public function testThePageOfAMemberShowsNoSessions(): void
    {
        service('accounts')->get((int) $this->ana->id);
        (new \Modules\Identity\Services\WebSessions(db_connect()))->start((int) $this->ana->id, '203.0.113.9', self::BROWSER_NAME);
        $this->watchAs($this->visitors);
        $path = 'admin/members/' . $this->ana->id;

        $this->assertStringNotContainsString(self::BROWSER_NAME, $this->page($path));

        config(Pms::class)->demo = false;

        $this->assertStringContainsString(self::BROWSER_NAME, $this->page($path));
    }

    public function testTheHeaderHasNoScanButtonOrActivityPill(): void
    {
        $this->watchAs($this->visitors);

        $header = $this->header($this->page('/'));
        $this->assertStringNotContainsString('data-activity-pill', $header);
        $this->assertStringNotContainsString('/libraries/scan-all', $header);
        $this->assertStringNotContainsString('href="/remote"', $header);

        config(Pms::class)->demo = false;
        $header                  = $this->header($this->page('/'));

        $this->assertStringContainsString('data-activity-pill', $header);
        $this->assertStringContainsString('/libraries/scan-all', $header);
        $this->assertStringContainsString('href="/remote"', $header);
    }

    public function testTheDashboardShowsNoFiguresOfTheServer(): void
    {
        $this->watchAs($this->visitors);

        $page = $this->page('admin');
        $this->assertStringNotContainsString('pms-admin-card', $page);
        $this->assertStringNotContainsString('pms-adminnav-badge', $page);
        $this->assertStringNotContainsString(esc(lang('Admin.overview.attention')), $page);
        // Its forms stay: the server's answer explains.
        $this->assertStringContainsString('action="/admin/health"', $page);

        config(Pms::class)->demo = false;
        $page                    = $this->page('admin');

        $this->assertStringContainsString('pms-admin-card', $page);
        $this->assertStringContainsString(esc(lang('Admin.overview.attention')), $page);
    }

    public function testErrorTextsOfScansAndFilesAreNotShown(): void
    {
        $this->db->table('scan_runs')->insert([
            'library_id' => $this->films->id,
            'kind'       => 'full',
            'status'     => 'failed',
            'started_at' => '2026-12-01 10:00:00+00',
            'message'    => 'scan-went-wrong',
        ]);
        $this->db->table('media_files')->where('id', $this->mediaFile('Broken.mp4'))->update(['status' => 'error', 'last_error' => 'probe-went-wrong']);
        $this->watchAs($this->admin);
        $library = 'libraries/' . $this->films->id;
        $token   = $this->device($this->admin, 'android');
        $run     = fn (): array => $this->json($this->bearer($token, 'GET', 'api/v1/' . $library))['last_run'];

        $this->assertStringNotContainsString('scan-went-wrong', $this->page($library));
        $this->assertStringNotContainsString('probe-went-wrong', $this->page('admin/report'));
        $this->assertNull($run()['message']);

        config(Pms::class)->demo = false;

        $this->assertStringContainsString('scan-went-wrong', $this->page($library));
        $this->assertStringContainsString('probe-went-wrong', $this->page('admin/report'));
        $this->assertSame('scan-went-wrong', $run()['message']);
    }

    public function testThePlayerHasNoWatchPartyAndNoSearchByItself(): void
    {
        $movie = $this->movie('Amber');
        $this->watchAs($this->visitors);
        $path = 'play/' . $movie['file'];

        $page = $this->page($path . '?party=ABCDEF');
        $this->assertStringNotContainsString('data-party', $page);
        $this->assertStringContainsString('data-auto="0"', $page);

        config(Pms::class)->demo = false;
        $page                    = $this->page($path);

        $this->assertStringContainsString('data-party-start', $page);
        $this->assertStringContainsString('data-auto="1"', $page);
    }

    public function testStoredSuggestionsShowWithoutATmdbToken(): void
    {
        $movie = $this->movie('The Matrix');
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 603]);
        $this->db->table('title_recommendations')->insert(['title_id' => $movie['id'], 'tmdb_id' => 604, 'position' => 0]);
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, 604, 'The Matrix Reloaded', '2003-05-15', '/p604.jpg', 'More of it.', [28], 7.1, 12694, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
        $profile = $this->profiles[(int) $this->visitors->id]->id;
        service('watchProgress')->markWatched($this->actorOf($this->visitors), $profile, $movie['id']);
        service('suggestionBuilder')->build($this->actorOf($this->visitors), $profile);
        $this->watchAs($this->visitors);

        $this->assertStringContainsString('The Matrix Reloaded', $this->page('suggestions'));
        $this->assertStringContainsString('The Matrix Reloaded', $this->page('/'));

        config(Pms::class)->demo = false;

        $this->assertStringContainsString(esc(lang('Discovery.noTmdb')), $this->page('suggestions'));
        $this->assertStringNotContainsString('The Matrix Reloaded', $this->page('/'));
    }

    public function testWithoutAStoredListSuggestionsAreEmptyRatherThanPreparing(): void
    {
        $this->watchAs($this->visitors);

        $page = $this->page('suggestions');

        $this->assertStringContainsString(esc(lang('Discovery.empty')), $page);
        $this->assertStringNotContainsString(esc(lang('Discovery.preparing')), $page);
        $this->assertStringNotContainsString(esc(lang('Discovery.noTmdb')), $page);
    }

    /** A device and a browser of other visitors, and then the sign-in of this one. */
    private function strangers(): void
    {
        service('devices')->create($this->visitors, self::DEVICE, 'android', false, '203.0.113.9');
        (new \Modules\Identity\Services\WebSessions(db_connect()))->start((int) $this->visitors->id, '203.0.113.9', self::BROWSER_NAME);
        $this->freshServices();
        $this->watchAs($this->visitors);
    }

    private function assertBanner(string $page): void
    {
        $this->assertMatchesRegularExpression('/<body [^>]*\bdata-demo>/', $page);
        $this->assertStringContainsString(esc(lang('App.demo.banner')), $page);
        $this->assertStringContainsString('href="' . esc(Demo::SOURCE_URL, 'attr') . '"', $page);
        $this->assertStringContainsString('href="' . esc(Demo::CREDITS_URL, 'attr') . '"', $page);
    }

    private function header(string $page): string
    {
        $this->assertSame(1, preg_match('#<header.*</header>#s', $page, $header));

        return $header[0];
    }
}
