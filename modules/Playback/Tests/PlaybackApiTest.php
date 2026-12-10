<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\App;
use Config\Pms;
use Modules\Playback\Tests\Support\SessionTestCase;
use Modules\Playback\Config\Streams;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Creating, reading, seeking and stopping playback sessions (docs/API.md).
 *
 * @internal
 */
final class PlaybackApiTest extends SessionTestCase
{
    public function testAPlayableFileIsServedDirectly(): void
    {
        $file = $this->mediaFile('Movie #1.mp4');
        $this->watchAs($this->ana);

        $response = $this->play($file, ['start_ms' => 5000]);
        $response->assertStatus(201);
        $response->assertHeader('Cache-Control', 'no-store');
        $session = $this->json($response);

        $this->assertSame('direct', $session['mode']);
        $this->assertSame([], $session['reasons']);
        $this->assertSame('video/mp4', $session['content_type']);
        $this->assertSame(5000, $session['start_offset_ms']);
        $this->assertSame(600_000, $session['duration_ms']);
        $this->assertMatchesRegularExpression('#^/stream/pmsg_[A-Za-z0-9_-]{43}/file$#', $session['url']);

        $media = $this->assertServed($session['url']);
        $media->assertHeader('X-Accel-Redirect', '/_media/main/ana/films/Movie%20%231.mp4');
        $this->assertSame([], $media->response()->getCookies());

        $row = $this->sessionRow($session['id']);
        $this->assertSame((int) $this->ana->id, (int) $row['user_id']);
        $this->assertSame($this->profiles[(int) $this->ana->id]->id, (int) $row['profile_id']);
        $this->assertSame($file, (int) $row['media_file_id']);

        $status = $this->json($this->api('GET', 'api/v1/playback/' . $session['id']));
        $this->assertSame('ready', $status['status']);
        $this->assertArrayNotHasKey('url', $status);
    }

    public function testOnlyTheCreateResponseEverHoldsTheToken(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));
        $token   = explode('/', $session['url'])[2];
        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);

        $stored = json_encode([
            $this->db->table('playback_sessions')->get()->getResultArray(),
            $this->db->table('audit_events')->get()->getResultArray(),
            $this->db->table('jobs')->get()->getResultArray(),
        ], JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($token, $stored);
        $this->assertStringContainsString(hash('sha256', $token), $stored);
        $this->assertStringContainsString('playback.revoked', $stored);

        foreach (glob(WRITEPATH . 'logs/*.log') ?: [] as $log) {
            $this->assertStringNotContainsString($token, (string) file_get_contents($log));
        }
    }

    public function testAnUnsupportedContainerIsRemuxedFromTheRequestedPosition(): void
    {
        $this->watchAs($this->ana);

        $session = $this->started($this->mediaFile('a.mkv'), ['start_ms' => 30_000]);

        $this->assertSame('remux', $session['mode']);
        $this->assertSame(['container_unsupported'], $session['reasons']);
        $this->assertSame('application/vnd.apple.mpegurl', $session['content_type']);
        $this->assertStringEndsWith('/hls/index.m3u8', $session['url']);

        $row = $this->sessionRow($session['id']);
        $this->assertSame(30_000, (int) $row['start_offset_ms']);
        $this->assertSame(1, (int) $row['audio_stream_index']);
        $this->assertSame('ana/films/a.mkv', $row['relative_path']);
        // Waiting for the supervisor.
        $this->fetch($session['url'])->assertStatus(503);

        $status = $this->json($this->api('GET', 'api/v1/playback/' . $session['id']));
        $this->assertSame('created', $status['status']);
        $this->assertNull($status['actual_offset_ms']);
        $this->assertNull($status['error']);
    }

    public function testTranscodedAudioKeepsTheClientsChannelLimit(): void
    {
        $file = $this->mediaFile('a.mkv', [$this->video(), $this->audio(1, 'dts', 6), $this->audio(2, 'ac3', 6)]);
        $this->watchAs($this->ana);

        $session = $this->started($file, ['audio_stream_index' => 2]);

        $this->assertSame('audio_transcode', $session['mode']);
        $this->assertSame([false, true], array_column($session['audio_tracks'], 'selected'));
        $row = $this->sessionRow($session['id']);
        $this->assertSame(2, (int) $row['audio_stream_index']);
        $this->assertSame(2, (int) $row['audio_channels']);
    }

    public function testCastUsesTheServerSideDeviceProfile(): void
    {
        // Casting is off by default and needs an address a television can reach (CastTest).
        service('settings')->set(Pms::class . '.castEnabled', true);
        config(App::class)->baseURL = 'https://pms.example.com/';
        $file = $this->mediaFile('a.mkv');
        $this->watchAs($this->ana);

        // Whatever the sender claims, Matroska is not listed for the device.
        $session = $this->started($file, ['target' => 'cast', 'capabilities' => ['containers' => ['mkv']]]);

        $this->assertSame('remux', $session['mode']);
        $this->assertSame('cast', $this->sessionRow($session['id'])['target']);
        $this->assertProblem($this->play($file, ['target' => 'cast', 'cast_device' => 'toaster']), 422, 'validation_failed');
    }

    public function testVideoIsNeverTranscoded(): void
    {
        $file = $this->mediaFile('a.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file), 422, 'video_transcode_disabled');
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    public function testImageSubtitlesAreRefusedAndListedWithoutAnAddress(): void
    {
        $file  = $this->mediaFile('a.mp4');
        $image = $this->subtitle($file, ['source' => 'embedded', 'stream_index' => 3, 'format' => 'hdmv_pgs_subtitle', 'is_text' => false]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['subtitle_id' => $image]), 422, 'image_subtitle_unsupported');

        $this->assertNull($this->started($file)['subtitles'][0]['url']);
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsCreateNothing(array $body, string $field): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);

        $response = $this->play($file, $body);

        $this->assertProblem($response, 422, 'validation_failed');
        $this->assertArrayHasKey($field, $this->json($response)['errors']);
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
    }

    public static function invalidRequests(): iterable
    {
        yield 'no file' => [['media_file_id' => null], 'media_file_id'];

        yield 'file as text' => [['media_file_id' => '1 OR 1=1'], 'media_file_id'];

        yield 'negative start' => [['start_ms' => -1], 'start_ms'];

        yield 'start after the end' => [['start_ms' => 600_000], 'start_ms'];

        yield 'unknown audio stream' => [['audio_stream_index' => 7], 'audio_stream_index'];

        yield 'unknown subtitle' => [['subtitle_id' => 999], 'subtitle_id'];

        yield 'unknown target' => [['target' => 'disk'], 'target'];

        yield 'no capabilities' => [['capabilities' => null], 'capabilities'];

        yield 'malformed capabilities' => [['capabilities' => ['video' => ['::']]], 'capabilities'];
    }

    public function testFilesThatCannotBePlayedNow(): void
    {
        $missing  = $this->mediaFile('gone.mp4');
        $broken   = $this->mediaFile('broken.mp4');
        $unprobed = $this->mediaFile('new.mp4');
        $deleted  = $this->mediaFile('deleted.mp4', write: false);
        $this->db->table('media_files')->where('id', $missing)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $this->db->table('media_files')->where('id', $broken)->update(['status' => 'error']);
        $this->db->table('media_files')->where('id', $unprobed)->update(['probed_at' => null, 'container' => null]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($missing), 422, 'file_missing');
        $this->assertProblem($this->play($deleted), 422, 'file_missing');
        $this->assertProblem($this->play($broken), 422, 'file_not_ready');
        $this->assertProblem($this->play($unprobed), 422, 'file_not_ready');
        $this->assertProblem($this->play(999_999), 404, 'not_found');
    }

    public function testStreamsAreLimitedButDirectPlayIsNot(): void
    {
        // The server's limit: the one per account has its own test.
        config(Streams::class)->maxStreamsPerAccount = 2;
        $remux  = $this->mediaFile('a.mkv');
        $direct = $this->mediaFile('b.mp4');
        $this->watchAs($this->ana);
        $first = $this->started($remux);
        $this->started($remux);

        $this->assertProblem($this->play($remux), 422, 'stream_limit_reached');
        $this->started($direct);
        // A session may always move within its own slot.
        $this->api('POST', "api/v1/playback/{$first['id']}/seek", ['position_ms' => 1000])->assertStatus(200);

        $this->api('DELETE', 'api/v1/playback/' . $first['id'])->assertStatus(204);
        $this->started($remux);
    }

    public function testSeekRestartsTheStreamUnderTheSameAddress(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mkv'));
        $direct  = $this->started($this->mediaFile('b.mp4'));
        $seek    = "api/v1/playback/{$session['id']}/seek";

        $status = $this->json($this->api('POST', $seek, ['position_ms' => 120_000]));

        $this->assertSame(120_000, $status['start_offset_ms']);
        $this->assertSame(2, (int) $this->sessionRow($session['id'])['generation']);
        $this->fetch($session['url'])->assertStatus(503);
        $this->assertProblem($this->api('POST', $seek, ['position_ms' => 600_000]), 422, 'validation_failed');
        $this->assertProblem($this->api('POST', $seek, []), 422, 'validation_failed');
        $this->assertProblem($this->api('POST', "api/v1/playback/{$direct['id']}/seek", ['position_ms' => 1]), 422, 'not_streaming');
    }

    public function testAFailedStreamReportsOnlyACode(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mkv'));
        $this->db->table('playback_sessions')->where('id', $session['id'])
            ->update(['status' => 'failed', 'error' => 'FFmpeg exited: ' . $this->root]);

        $response = $this->api('GET', 'api/v1/playback/' . $session['id']);

        $this->assertSame('stream_failed', $this->json($response)['error']);
        $this->assertStringNotContainsString($this->root, (string) $response->response()->getBody());
        $this->assertRefused($session['url']);
    }

    public function testStoppingRevokesTheGrant(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));
        $this->assertServed($session['url']);

        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);

        $this->assertRefused($session['url']);
        $this->assertProblem($this->api('GET', 'api/v1/playback/' . $session['id']), 404, 'not_found');
        $this->assertProblem($this->api('DELETE', 'api/v1/playback/' . $session['id']), 404, 'not_found');
        $this->assertProblem($this->api('GET', 'api/v1/playback/not-an-id'), 404, 'not_found');
    }
}
