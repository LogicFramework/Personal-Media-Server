<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Encryption;
use Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\TmdbTokenStore;
use Modules\Playback\Config\Services as Playback;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Hls\VideoEncoder;

/**
 * The settings of the running server as the app of an administrator uses them.
 *
 * @internal
 */
final class SettingsApiTest extends AdminTestCase
{
    use SignedInApp;

    private const TMDB_TOKEN = 'eyJhbGciOiJIUzI1NiJ9.eyJhdWQiOiJ4In0.signature-of-the-token';

    private const KEY = 'encryption-key-nobody-may-see-32';

    private const NAMES = [
        'max_streams', 'stream_idle_seconds', 'completed_cache_minutes', 'grant_idle_hours',
        'grant_lifetime_hours', 'cache_limit_gib', 'cache_hard_limit_gib',
    ];

    private const WRITES = [
        ['PATCH', 'settings', ['max_streams' => 3]],
        ['PUT', 'settings/cast', ['enabled' => true, 'device' => 'google_tv_streamer']],
        ['PUT', 'settings/transcoding', ['enabled' => true, 'max_height' => 720, 'encoder' => 'vaapi']],
        ['POST', 'settings/reset', null],
    ];

    protected function freshServices(): void
    {
        parent::freshServices();
        config(Encryption::class)->key = self::KEY;
        config(Metadata::class)->tmdbToken = '';
        Services::resetSingle('encrypter');
    }

    public function testShowsTheSettingsInForce(): void
    {
        $settings = $this->read($this->app($this->admin));

        $this->assertSame(['values', 'ranges', 'transcoding', 'cast', 'media_roots', 'cache_path'], array_keys($settings));
        $this->assertSame(self::NAMES, array_keys($settings['values']));
        $this->assertSame(self::NAMES, array_keys($settings['ranges']));
        $this->assertSame(['min' => 1, 'max' => 16], $settings['ranges']['max_streams']);
        $this->assertSame(['enabled', 'max_height', 'heights', 'encoder', 'encoders'], array_keys($settings['transcoding']));
        $this->assertSame([720, 1080], $settings['transcoding']['heights']);
        $this->assertSame(['software', 'vaapi', 'nvenc'], $settings['transcoding']['encoders']);
        $this->assertSame(['enabled', 'device', 'devices', 'problem', 'base_url'], array_keys($settings['cast']));
        $this->assertSame(['main: ' . $this->root], $settings['media_roots']);
        $this->assertNotSame('', $settings['cache_path']);
    }

    public function testEveryChangeNeedsAConfirmedPassword(): void
    {
        $token = $this->app($this->admin);

        foreach (self::WRITES as [$method, $path, $body]) {
            $this->assertProblem($this->write($token, $method, $path, $body), 403, 'password_confirmation_required');
        }

        $this->assertSame([], $this->audited('settings.changed'));
        $this->assertSame([], $this->audited('settings.reset'));

        $this->confirm($token);

        foreach (self::WRITES as [$method, $path, $body]) {
            $this->write($token, $method, $path, $body)->assertStatus(200);
        }

        $this->travel(901);

        foreach (self::WRITES as [$method, $path, $body]) {
            $this->assertProblem($this->write($token, $method, $path, $body), 403, 'password_confirmation_required');
        }
    }

    public function testPatchChangesOnlyWhatIsSent(): void
    {
        $token  = $this->confirmedApp();
        $before = $this->read($token)['values'];

        $response = $this->write($token, 'PATCH', 'settings', ['max_streams' => 3]);

        $response->assertStatus(200);
        $this->assertSame(['max_streams' => 3] + $before, $this->json($response)['values']);
        $this->assertSame(['max_streams' => 3] + $before, $this->read($token)['values']);
        $this->assertCount(1, $this->audited('settings.changed'));
        $this->assertSame(['maxStreams' => 3], json_decode($this->audited('settings.changed')[0]['context'], true));
    }

    public function testOneBadValueSavesNothing(): void
    {
        $token  = $this->confirmedApp();
        $before = $this->read($token)['values'];

        foreach (
            [
                [['max_streams' => 3, 'grant_lifetime_hours' => 0], ['grant_lifetime_hours']],
                [['max_streams' => 3, 'cache_hard_limit_gib' => 1], ['cache_hard_limit_gib']],
                [['max_streams' => '3'], ['max_streams']],
                [['max_streams' => 3.5], ['max_streams']],
                [['max_streams' => 3, 'grant_idle_hours' => null], ['grant_idle_hours']],
                [['max_streams' => 3, 'nonsense' => 1], ['nonsense']],
                [['maxStreams' => 3], ['maxStreams']],
                [[], ['body']],
                [[1], ['body']],
            ] as [$body, $fields]
        ) {
            $response = $this->write($token, 'PATCH', 'settings', $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame($fields, array_keys($this->json($response)['errors']));
        }

        $this->assertSame($before, $this->read($token)['values']);
        $this->assertSame([], $this->audited('settings.changed'));
    }

    public function testAPartialBodyNeverSwitchesAnythingOff(): void
    {
        $token = $this->confirmedApp();
        $this->write($token, 'PUT', 'settings/cast', ['enabled' => true, 'device' => 'google_tv_streamer'])->assertStatus(200);
        $this->write($token, 'PUT', 'settings/transcoding', ['enabled' => true, 'max_height' => 720, 'encoder' => 'vaapi'])->assertStatus(200);

        foreach (
            [
                ['settings/cast', ['device' => 'google_tv_streamer'], ['enabled']],
                ['settings/cast', ['enabled' => false], ['device']],
                ['settings/cast', ['enabled' => '0', 'device' => 'google_tv_streamer'], ['enabled']],
                ['settings/cast', ['enabled' => false, 'device' => 'toaster'], ['device']],
                ['settings/cast', [], ['enabled', 'device']],
                ['settings/transcoding', ['max_height' => 720, 'encoder' => 'vaapi'], ['enabled']],
                ['settings/transcoding', ['enabled' => false, 'encoder' => 'vaapi'], ['max_height']],
                ['settings/transcoding', ['enabled' => false, 'max_height' => '720', 'encoder' => 'vaapi'], ['max_height']],
                ['settings/transcoding', ['enabled' => false, 'max_height' => 720], ['encoder']],
                ['settings/transcoding', ['enabled' => false, 'max_height' => 2160, 'encoder' => 'vaapi'], ['max_height']],
                ['settings/transcoding', ['enabled' => false, 'max_height' => 720, 'encoder' => 'magic'], ['encoder']],
                ['settings/transcoding', [], ['enabled', 'max_height', 'encoder']],
            ] as [$path, $body, $fields]
        ) {
            $response = $this->write($token, 'PUT', $path, $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame($fields, array_keys($this->json($response)['errors']));
        }

        $this->freshServices();
        $this->assertTrue(Playback::castSupport()->enabled());
        $this->assertEquals(new TranscodeSettings(true, 720, VideoEncoder::Vaapi), TranscodeSettings::current());

        $cast = $this->write($token, 'PUT', 'settings/cast', ['enabled' => false, 'device' => 'google_tv_streamer']);
        $cast->assertStatus(200);
        $this->assertFalse($this->json($cast)['cast']['enabled']);

        $transcoding = $this->write($token, 'PUT', 'settings/transcoding', ['enabled' => false, 'max_height' => 720, 'encoder' => 'vaapi']);
        $transcoding->assertStatus(200);
        $this->assertFalse($this->json($transcoding)['transcoding']['enabled']);
    }

    public function testResetReturnsToTheConfiguration(): void
    {
        $token    = $this->confirmedApp();
        $defaults = $this->read($token);
        $this->write($token, 'PATCH', 'settings', ['max_streams' => 3])->assertStatus(200);

        $response = $this->write($token, 'POST', 'settings/reset', null);

        $response->assertStatus(200);
        $this->assertSame($defaults, $this->json($response));
        $this->assertCount(1, $this->audited('settings.reset'));
    }

    public function testNoSecretIsReturned(): void
    {
        $token = $this->app($this->admin);
        TmdbTokenStore::save(self::TMDB_TOKEN);
        $this->assertSame(self::TMDB_TOKEN, TmdbTokenStore::read());

        $response = $this->bearer($token, 'GET', 'api/v1/admin/settings');

        $response->assertStatus(200);
        $body = (string) $response->response()->getBody();

        foreach ([self::TMDB_TOKEN, self::KEY, base64_encode(self::KEY), bin2hex(self::KEY)] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function testResponsesMatchTheDescription(): void
    {
        $settings = $this->read($this->app($this->admin));
        $document = json_decode((string) file_get_contents(ROOTPATH . 'docs/openapi.yaml'), true, 512, JSON_THROW_ON_ERROR);
        $schema   = $document['components']['schemas']['Settings']['properties'];

        $this->assertSame(array_keys($schema), array_keys($settings));

        foreach (['transcoding', 'cast'] as $name) {
            $this->assertSame(array_keys($schema[$name]['properties']), array_keys($settings[$name]), $name);
        }

        foreach (['SettingValues' => $settings['values'], 'SettingRanges' => $settings['ranges']] as $name => $object) {
            $this->assertSame(array_keys($document['components']['schemas'][$name]['properties']), array_keys($object), $name);
        }
    }

    /** The token of an administrator whose password was just confirmed. */
    private function confirmedApp(): string
    {
        $token = $this->app($this->admin);
        $this->confirm($token);

        return $token;
    }

    /** @param array<string, mixed>|null $body */
    private function write(string $token, string $method, string $path, ?array $body): TestResponse
    {
        return $this->bearer($token, $method, 'api/v1/admin/' . $path, $body);
    }

    /** @return array<string, mixed> */
    private function read(string $token): array
    {
        $response = $this->bearer($token, 'GET', 'api/v1/admin/settings');
        $response->assertStatus(200);

        return $this->json($response);
    }
}
