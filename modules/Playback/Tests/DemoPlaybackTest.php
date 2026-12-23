<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\App;
use Config\Pms;
use Modules\Activity\Tests\Support\ActivityTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Playback in the public demo: Direct Play only, so no visitor starts FFmpeg or
 * fills the HLS cache, and nothing is remembered about what was watched.
 *
 * @internal
 */
final class DemoPlaybackTest extends ActivityTestCase
{
    private bool $demoBefore = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->demoBefore = config(Pms::class)->demo;
        config(Pms::class)->demo = true;
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demo = $this->demoBefore;
        // The settings service keeps what it read: not for the next test.
        service('settings')->forget(Pms::class . '.videoTranscodeEnabled');
        service('settings')->forget(Pms::class . '.castEnabled');

        parent::tearDown();
    }

    public function testAFileTheBrowserPlaysStartsDirectly(): void
    {
        $this->watchAs($this->ana);

        $session = $this->started($this->mediaFile('a.mp4'));

        $this->assertSame('direct', $session['mode']);
        $this->assertServed($session['url']);
    }

    /** @return iterable<string, array{string, array{string, string}, string, list<string>}> */
    public static function filesThatWouldBeConverted(): iterable
    {
        yield 'remux, no container claimed' => ['a.mp4', ['h264', 'High'], 'aac', []];
        yield 'audio conversion' => ['a.mp4', ['h264', 'High'], 'dts', ['mp4']];
        yield 'video conversion' => ['a.mp4', ['mpeg4', 'Simple'], 'aac', ['mp4']];
    }

    /**
     * @param array{string, string} $video      codec and profile
     * @param list<string>          $containers what the client claims to open
     */
    #[DataProvider('filesThatWouldBeConverted')]
    public function testAFileThatWouldBeConvertedGetsNoStream(string $name, array $video, string $audio, array $containers): void
    {
        // Even where the server would convert video.
        service('settings')->set(Pms::class . '.videoTranscodeEnabled', true);
        $file = $this->mediaFile($name, [$this->video(...$video), $this->audio(1, $audio)]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($file, ['capabilities' => ['containers' => $containers] + self::BROWSER]), 403, 'demo_mode');
        $this->assertNothingStarted();
    }

    public function testNothingIsConvertedForACastDeviceOrASubtitleToDraw(): void
    {
        service('settings')->set(Pms::class . '.videoTranscodeEnabled', true);
        service('settings')->set(Pms::class . '.castEnabled', true);
        config(App::class)->baseURL = 'https://pms.example.com/';
        $mkv   = $this->mediaFile('a.mkv');
        $mp4   = $this->mediaFile('b.mp4');
        $image = $this->subtitle($mp4, ['source' => 'embedded', 'stream_index' => 3, 'format' => 'hdmv_pgs_subtitle', 'is_text' => false]);
        $this->watchAs($this->ana);

        $this->assertProblem($this->play($mkv, ['target' => 'cast']), 403, 'demo_mode');
        $this->assertProblem($this->play($mp4, ['subtitle_id' => $image]), 403, 'demo_mode');
        $this->assertNothingStarted();

        // The player is not offered what would be refused.
        $this->assertSame([false], array_column($this->started($mp4)['subtitles'], 'burn_in'));
    }

    public function testAStreamFromBeforeTheDemoIsNeitherSoughtNorWokenNorServed(): void
    {
        config(Pms::class)->demo = false;
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mkv'));
        config(Pms::class)->demo = true;

        $this->assertProblem($this->api('POST', "api/v1/playback/{$session['id']}/seek", ['position_ms' => 30_000]), 403, 'demo_mode');
        $this->assertSame(0, (int) $this->sessionRow($session['id'])['start_offset_ms']);

        $this->db->table('playback_sessions')->where('id', $session['id'])->update(['status' => 'idle']);
        $this->assertRefused($session['url']);
        $this->assertSame('idle', $this->sessionRow($session['id'])['status']);
    }

    public function testProgressIsAcceptedAndNotSaved(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session = $this->started($movie['file']);
        $token   = explode('/', $session['url'])[2];

        $this->playerRequest($token, '{"position_ms":60000,"state":"playing","release":false}')->assertStatus(204);
        $this->assertNull($this->sessionRow($session['id'])['revoked_at']);
        $this->playerRequest($token, '{"position_ms":600000,"state":"ended","release":true}')->assertStatus(204);

        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertNothingWatched();
    }

    public function testStoppingASessionSavesNothing(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session = $this->started($movie['file'], ['start_ms' => 200_000]);

        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);

        $this->assertNothingWatched();
    }

    public function testEndingPlaybackLeavesNoAuditRow(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session  = $this->started($movie['file']);
        $released = $this->started($movie['file']);

        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);
        $this->playerRequest(explode('/', $released['url'])[2], '{"position_ms":1000,"state":"paused","release":true}')->assertStatus(204);

        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertNotNull($this->sessionRow($released['id'])['revoked_at']);
        $this->dontSeeInDatabase('audit_events', ['event' => 'playback.revoked']);
    }

    public function testAConvertedSubtitleQueuesNothing(): void
    {
        $file  = $this->mediaFile('a.mp4');
        $ready = $this->subtitle($file, ['relative_path' => 'a.en.srt', 'cache_status' => 'ready', 'cache_name' => 'subtitles/ab/' . str_repeat('ab', 32) . '.vtt']);
        $this->watchAs($this->ana);

        $this->started($file, ['subtitle_id' => $ready]);

        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
    }

    public function testAFailedSubtitleConversionIsNotTriedAgain(): void
    {
        $file   = $this->mediaFile('a.mp4');
        $failed = $this->subtitle($file, ['relative_path' => 'a.en.srt', 'cache_status' => 'failed']);
        $this->watchAs($this->ana);

        $this->started($file, ['subtitle_id' => $failed]);

        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
    }

    private function assertNothingStarted(): void
    {
        $this->assertSame(0, $this->db->table('playback_sessions')->countAllResults());
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());
    }

    private function assertNothingWatched(): void
    {
        $this->assertSame([], $this->progressRows());
        $this->assertSame(0, $this->db->table('watch_history')->countAllResults());
    }
}
