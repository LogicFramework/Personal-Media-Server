<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\TestResponse;
use Config\App;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Cast\CastSupport;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Google Cast on the server (docs/STREAMING.md §9): the setting, what the player
 * page allows, cast sessions and what a television fetches with the grant alone.
 *
 * @internal
 */
final class CastTest extends ActivityTestCase
{
    private const BASE = 'https://pms.example.com/';
    private const SDK  = 'https://www.gstatic.com/cv/js/sender/v1/';

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['castSupport', 'castMetadata', 'artworkStore', 'titleArtwork', 'settings'] as $name) {
            AppServices::resetSingle($name);
        }
    }

    /** @return iterable<string, array{string, bool, string|null}> */
    public static function addresses(): iterable
    {
        yield 'public host name' => ['https://pms.example.com/', false, null];

        yield 'public address' => ['https://8.8.8.8/', false, null];

        yield 'plain HTTP' => ['http://pms.example.com/', false, CastSupport::INSECURE];

        yield 'localhost' => ['http://localhost:8080/', false, CastSupport::LOCAL];

        yield 'loopback over HTTPS' => ['https://127.0.0.1/', false, CastSupport::LOCAL];

        yield 'IPv6 loopback' => ['https://[::1]/', false, CastSupport::LOCAL];

        yield 'home network address' => ['https://192.168.1.10/', false, CastSupport::PRIVATE_NETWORK];

        yield 'single word' => ['https://nas/', false, CastSupport::PRIVATE_NETWORK];

        yield 'mDNS name' => ['https://nas.local/', false, CastSupport::PRIVATE_NETWORK];

        yield 'home.arpa' => ['https://pms.home.arpa/', false, CastSupport::PRIVATE_NETWORK];

        yield 'private authority' => ['https://pms.example.com/', true, CastSupport::PRIVATE_NETWORK];
    }

    #[DataProvider('addresses')]
    public function testSaysWhyATelevisionCannotReachAnAddress(string $url, bool $privateCertificate, ?string $problem): void
    {
        $this->assertSame($problem, CastSupport::problemOf($url, $privateCertificate));
    }

    public function testCastingIsOffUnlessSwitchedOn(): void
    {
        $this->reachable();
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);

        $this->assertFalse(Services::castSupport()->enabled());
        $this->assertProblem($this->play($file, ['target' => 'cast']), 403, 'cast_disabled');
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());

        $page = $this->player($file);
        $this->assertStringNotContainsString('data-cast', $page->response()->getBody());
        $this->assertStringNotContainsString('google-cast-launcher', $page->response()->getBody());
        $this->assertStringNotContainsString('gstatic', $this->policyOf($page));
    }

    public function testNoCastSessionForAnAddressATelevisionCannotReach(): void
    {
        $this->switchOn();
        config(App::class)->baseURL = 'http://localhost:8080/';
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['target' => 'cast']), 422, 'cast_unreachable');

        $page = $this->player($file);
        $body = (string) $page->response()->getBody();
        $this->assertStringContainsString('data-cast-problem', $body);
        $this->assertStringNotContainsString('data-cast-sdk', $body);
        $this->assertStringNotContainsString('gstatic', $this->policyOf($page));
        // The browser plays as before.
        $this->started($file);
    }

    public function testThePlayerPageAllowsGooglesSenderOnlyWhenCastingCanWork(): void
    {
        $this->switchOn();
        $this->reachable();
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);

        $page = $this->player($file);
        $body = (string) $page->response()->getBody();
        $this->assertStringContainsString('data-cast-sdk="' . self::SDK . 'cast_sender.js?loadCastFramework=1"', html_entity_decode($body));
        $this->assertStringContainsString('data-cast-base="' . self::BASE . '"', html_entity_decode($body));
        $this->assertStringContainsString('<google-cast-launcher></google-cast-launcher>', $body);
        // The script is added by the player; the page has no remote script of its own.
        $this->assertStringNotContainsString('<script src="https:', $body);

        $policy = $this->policyOf($page);
        $this->assertMatchesRegularExpression('#script-src [^;]*' . preg_quote(self::SDK, '#') . '#', $policy);
        $this->assertStringContainsString('https://www.gstatic.com/cast/sdk/libs/sender/', $policy);
        $this->assertStringContainsString('https://www.gstatic.com/eureka/clank/', $policy);
        $this->assertMatchesRegularExpression("#style-src [^;]*'sha256-#", $policy);
        $this->assertStringNotContainsString('unsafe-inline', $policy);
        // Not the whole host, which serves much more.
        $this->assertDoesNotMatchRegularExpression('#https://www\.gstatic\.com[ ;]#', $policy);

        $this->assertStringNotContainsString('gstatic', $this->policyOf($this->fresh('libraries/' . $this->films->id)));
    }

    /** Styled subtitles: JASSUB compiles WebAssembly on the player page only (docs/SECURITY.md). */
    public function testOnlyThePlayerPageMayCompileWebAssembly(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);

        $policy = $this->policyOf($this->player($file));
        $this->assertMatchesRegularExpression("/script-src [^;]*'wasm-unsafe-eval'/", $policy);
        $this->assertStringNotContainsString(" 'unsafe-eval'", $policy);
        $this->assertMatchesRegularExpression("/worker-src 'self'/", $policy);

        $this->assertStringNotContainsString('wasm-unsafe-eval', $this->policyOf($this->fresh('')));
    }

    public function testACastSessionNamesWhatTheTelevisionNeeds(): void
    {
        $this->switchOn();
        $this->reachable();
        $movie  = $this->movie('Aspen');
        $poster = $this->picture($movie['id'], 'poster');
        $this->watchAs($this->ana);

        $session = $this->started($movie['file'], ['target' => 'cast']);
        $token   = explode('/', $session['url'])[2];

        $this->assertSame([
            'base_url'  => self::BASE,
            'title'     => 'Aspen',
            'subtitle'  => null,
            'image_url' => self::BASE . 'stream/' . $token . '/poster',
        ], $session['cast']);
        $this->assertSame('cast', $this->sessionRow($session['id'])['target']);

        // The television sends no cookie: the grant alone opens the picture.
        $served = $this->assertServed('/stream/' . $token . '/poster');
        $served->assertHeader('X-Accel-Redirect', '/_cache/' . $poster);
        $served->assertHeader('Content-Type', 'image/jpeg');
        $served->assertHeader('Access-Control-Allow-Origin', '*');
        $this->fetch('/images/1')->assertHeaderMissing('X-Accel-Redirect');

        // A browser session has no use for it, and an ended grant opens nothing.
        $browser = $this->started($movie['file']);
        $this->assertArrayNotHasKey('cast', $browser);
        $this->assertRefused(str_replace('/file', '/poster', $browser['url']));

        Services::grants()->revoke($session['id']);
        $this->assertRefused('/stream/' . $token . '/poster');
        $this->assertRefused('/stream/pmsg_' . str_repeat('A', 43) . '/poster');
    }

    public function testAFileWithoutATitleOrPictureIsNamedByItsFileName(): void
    {
        $this->switchOn();
        $this->reachable();
        $file = $this->mediaFile('Holiday.mp4');
        $this->watchAs($this->ana);

        $session = $this->started($file, ['target' => 'cast']);

        $this->assertSame('Holiday.mp4', $session['cast']['title']);
        $this->assertNull($session['cast']['image_url']);
        $this->assertRefused(str_replace('/file', '/poster', $session['url']));
    }

    public function testCastingGivesNoAccessToWhatTheAccountMayNotPlay(): void
    {
        $this->switchOn();
        $this->reachable();
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->bob);

        $this->assertProblem($this->play($file, ['target' => 'cast']), 404, 'not_found');
    }

    public function testTheAdministratorsDeviceDecidesWhatIsConverted(): void
    {
        $this->switchOn();
        $this->reachable();
        // H.264 level 5.2: only the newer device takes it.
        $file = $this->mediaFile('a.mp4', [['level' => 52] + $this->video(), $this->audio(1)]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['target' => 'cast']), 422, 'video_transcode_disabled');

        service('settings')->set(Pms::class . '.castDevice', 'google_tv_streamer');
        $this->assertSame('direct', $this->started($file, ['target' => 'cast'])['mode']);
    }

    public function testSubtitlesAreMovedForAStreamThatStartsPartWayThrough(): void
    {
        $this->switchOn();
        $this->reachable();
        $file = $this->mediaFile('a.mp4');
        $id   = $this->subtitle($file, ['relative_path' => 'a.srt']);
        $name = 'subtitles/ab/' . str_repeat('ab', 32) . '.vtt';
        mkdir($this->cache . '/subtitles/ab', recursive: true);
        file_put_contents($this->cache . '/' . $name, "WEBVTT\n\n00:00:05.000 --> 00:00:06.000\nearly\n\n00:00:20.000 --> 00:00:22.000\nlate\n");
        $this->db->table('subtitles')->where('id', $id)->update(['cache_status' => 'ready', 'cache_name' => $name]);
        $this->watchAs($this->ana);

        $url = $this->started($file, ['target' => 'cast'])['subtitles'][0]['url'];

        $this->assertServed($url)->assertHeader('X-Accel-Redirect', '/_cache/' . $name);

        $moved = $this->fetch($url . '?offset_ms=14000');
        $moved->assertStatus(200);
        $moved->assertHeader('Access-Control-Allow-Origin', '*');
        $moved->assertHeaderMissing('X-Accel-Redirect');
        $this->assertStringContainsString('text/vtt', $moved->response()->getHeaderLine('Content-Type'));
        $this->assertSame("WEBVTT\n\n00:00:06.000 --> 00:00:08.000\nlate\n", rtrim((string) $moved->response()->getBody(), "\n") . "\n");

        foreach (['?offset_ms=-1', '?offset_ms=abc', '?offset_ms=999999999', '?offset_ms[]=1'] as $wrong) {
            $this->fetch($url . $wrong)->assertStatus(404);
        }
    }

    public function testAPreflightAllowsTheHeadersCastAsksFor(): void
    {
        $url = '/stream/pmsg_' . str_repeat('A', 43) . '/poster';

        $answer = $this->fetch($url, 'OPTIONS');

        $answer->assertStatus(204);
        $answer->assertHeader('Access-Control-Allow-Origin', '*');
        $answer->assertHeader('Access-Control-Allow-Headers', 'Content-Type, Accept-Encoding, Range');
    }

    /** The shared include must not open the signed-in deliveries to other origins. */
    public function testNginxAddsCorsOnlyToWhatCameThroughAStreamOrPictureAddress(): void
    {
        $maps     = (string) file_get_contents(ROOTPATH . 'deploy/nginx/pms-http.conf');
        $internal = (string) file_get_contents(ROOTPATH . 'deploy/nginx/pms-internal.conf');

        // The picture rule to the letter: a wider one would open other addresses.
        $artwork = preg_quote('"~^/artwork/pmsa_[0-9a-f_]+(\?.*)?$" "*";', '/');
        $this->assertSame(1, preg_match('/map \$request_uri \$pms_cors_origin \{\s*"~\^\/stream\/" "\*";\s*' . $artwork . '\s*default\s+"";\s*\}/', $maps));
        $this->assertStringContainsString('add_header Access-Control-Allow-Origin $pms_cors_origin always;', $internal);
        $this->assertStringNotContainsString('Access-Control-Allow-Origin "*"', $internal);
    }

    private function switchOn(): void
    {
        service('settings')->set(Pms::class . '.castEnabled', true);
    }

    private function reachable(): void
    {
        config(App::class)->baseURL = self::BASE;
    }

    /** A page with a response and policy of its own, as every request has in production. */
    private function fresh(string $path): TestResponse
    {
        AppServices::resetSingle('response');
        AppServices::resetSingle('csp');
        $response = $this->visit($path);
        $response->assertStatus(200);

        return $response;
    }

    private function player(int $fileId): TestResponse
    {
        return $this->fresh('play/' . $fileId);
    }

    private function policyOf(TestResponse $response): string
    {
        $sent = $response->response();
        // Feature tests stop short of send(), which is where the header is built.
        $sent->getCSP()->finalize($sent);

        return $sent->getHeaderLine('Content-Security-Policy') . ';';
    }

    /** A stored picture of a matched title; its name in the cache. */
    private function picture(int $titleId, string $kind): string
    {
        $name = 'artwork/cd/' . str_repeat('cd', 32) . '.jpg';
        mkdir($this->cache . '/artwork/cd', recursive: true);
        file_put_contents($this->cache . '/' . $name, 'jpeg');
        $this->db->table('titles')->where('id', $titleId)->update(['metadata_status' => 'matched']);
        $this->db->table('images')->insert([
            'title_id' => $titleId, 'kind' => $kind, 'remote_path' => '/p.jpg',
            'local_name' => $name, 'fetched_at' => '2026-12-01 00:00:00+00',
        ]);

        return $name;
    }
}
