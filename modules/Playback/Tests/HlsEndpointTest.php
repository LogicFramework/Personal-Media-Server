<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services as AppServices;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Grants\IssuedGrant;

/**
 * @internal
 */
final class HlsEndpointTest extends PlaybackTestCase
{
    use FeatureTestTrait;

    public function testNotReadyUntilThePlaylistExists(): void
    {
        $grant = $this->stream();

        $this->request($grant, 'index.m3u8')->assertStatus(503);

        $this->activate($grant);
        $result = $this->request($grant, 'index.m3u8');
        $result->assertStatus(503);
        $result->assertHeader('Retry-After', '1');
    }

    public function testServesPlaylistAndSegmentsThroughNginx(): void
    {
        $grant = $this->stream();
        $this->activate($grant, ['index.m3u8', 'init.mp4', 'seg00000.m4s']);

        foreach ([
            'index.m3u8'   => 'application/vnd.apple.mpegurl',
            'init.mp4'     => 'video/mp4',
            'seg00000.m4s' => 'video/iso.segment',
        ] as $name => $type) {
            $result = $this->request($grant, $name);
            $result->assertStatus(200);
            $result->assertHeader('X-Accel-Redirect', "/_cache/hls/{$grant->id}/1/{$name}");
            $result->assertHeader('Content-Type', $type);
        }
    }

    public function testOnlyGeneratedMediaFilesCanBeRequested(): void
    {
        $grant = $this->stream();
        $this->activate($grant, ['ffmpeg.log', 'index.m3u8.tmp']);

        foreach (['ffmpeg.log', 'index.m3u8.tmp', 'seg00001.m4s', 'seg1.m4s'] as $name) {
            $this->assertRefused($this->request($grant, $name));
        }
    }

    public function testDirectAndHlsGrantsAreNotInterchangeable(): void
    {
        $hls    = $this->stream();
        $direct = Services::grants()->issue('main', 'a.mp4');
        $this->activate($direct, ['index.m3u8']);

        $this->assertRefused($this->request($direct, 'index.m3u8'));

        AppServices::resetSingle('response');
        $this->assertRefused($this->get("stream/{$hls->token}/file"));
    }

    public function testRevokedGrantIsRefusedEvenWithFilesPresent(): void
    {
        $grant = $this->stream();
        $this->activate($grant, ['index.m3u8']);
        Services::grants()->revoke($grant->id);

        $this->assertRefused($this->request($grant, 'index.m3u8'));
    }

    public function testRequestWakesAnIdleStream(): void
    {
        $grant = $this->stream();
        $this->db->table('playback_sessions')->where('id', $grant->id)->update(['status' => 'idle']);

        $this->request($grant, 'seg00003.m4s')->assertStatus(503);

        $this->assertSame('created', Services::grants()->state($grant->id)['status']);
    }

    private function stream(): IssuedGrant
    {
        return Services::grants()->issue('main', 'a.mp4', mode: 'remux');
    }

    /**
     * @param list<string> $files
     */
    private function activate(IssuedGrant $grant, array $files = []): void
    {
        $this->db->table('playback_sessions')->where('id', $grant->id)->update(['status' => 'active']);
        $directory = Services::hlsCache()->prepare($grant->id, 1);

        foreach ($files as $file) {
            file_put_contents($directory . '/' . $file, 'x');
        }
    }

    private function request(IssuedGrant $grant, string $name): TestResponse
    {
        AppServices::resetSingle('response');

        return $this->get("stream/{$grant->token}/hls/{$name}");
    }

    private function assertRefused(TestResponse $result): void
    {
        $result->assertStatus(404);
        $result->assertHeaderMissing('X-Accel-Redirect');
    }
}
