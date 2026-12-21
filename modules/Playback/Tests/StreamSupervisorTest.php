<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\I18n\Time;
use Config\Database;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\Grants\IssuedGrant;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Playback\Services\Sessions\PlaybackLimits;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Hls\VideoEncoder;
use Modules\Playback\Tests\Support\FakeInspector;
use Modules\Playback\Tests\Support\FakeLauncher;

/**
 * @internal
 */
final class StreamSupervisorTest extends PlaybackTestCase
{
    private FakeLauncher $launcher;
    private FakeInspector $inspector;
    private StreamSupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->launcher     = new FakeLauncher();
        $this->inspector  = new FakeInspector();
        $this->supervisor = $this->supervisor();
    }

    public function testStartsPendingStreamsUpToTheLimit(): void
    {
        $first  = $this->stream();
        $second = $this->stream();
        $third  = $this->stream();
        Services::grants()->issue('main', 'a.mp4'); // Direct Play needs no process.

        $this->supervisor->tick();

        $this->assertCount(2, $this->launcher->processes);
        $this->assertSame('active', $this->streamStatus($first));
        $this->assertSame('active', $this->streamStatus($second));
        $this->assertSame('created', $this->streamStatus($third));

        $this->launcher->processes[0]->finish(0);
        $this->supervisor->tick();

        $this->assertSame('complete', $this->streamStatus($first));
        $this->assertSame('active', $this->streamStatus($third));
    }

    public function testLimitsSavedWhileRunningApplyAtTheNextTick(): void
    {
        $first  = $this->stream();
        $second = $this->stream();
        $this->supervisor->applyLimits(new PlaybackLimits(1, 90, 1800, 14400, 86400, 1_000_000, 2_000_000));

        $this->supervisor->tick();

        $this->assertSame('active', $this->streamStatus($first));
        $this->assertSame('created', $this->streamStatus($second));

        $this->supervisor->applyLimits(new PlaybackLimits(2, 90, 1800, 14400, 86400, 1_000_000, 2_000_000));
        $this->supervisor->tick();

        $this->assertSame('active', $this->streamStatus($second));
    }

    public function testRevocationKillsTheProcessAndRemovesTheCache(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();
        $directory = Services::hlsCache()->directory($grant->id, 1);
        $this->assertDirectoryExists($directory);

        Services::grants()->revoke($grant->id);
        $this->supervisor->tick();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame('stopped', $this->streamStatus($grant));
    }

    public function testIdleStreamIsStoppedAndRestartedByTheNextRequest(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();

        $this->advance('90 seconds');
        $this->supervisor->tick();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertSame('idle', $this->streamStatus($grant));
        $this->supervisor->tick();
        $this->assertCount(1, $this->launcher->processes);

        Services::grants()->wake($grant->id);
        $this->supervisor->tick();

        $this->assertCount(2, $this->launcher->processes);
        $this->assertSame('active', $this->streamStatus($grant));
    }

    public function testFinishedStreamKeepsItsFilesForAWhile(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();
        $this->launcher->processes[0]->finish(0);
        $this->supervisor->tick();

        $this->advance('29 minutes');
        $this->supervisor->tick();
        $this->assertSame('complete', $this->streamStatus($grant));

        $this->advance('1 minute');
        $this->supervisor->tick();
        $this->assertSame('idle', $this->streamStatus($grant));
        $this->assertDirectoryDoesNotExist(Services::hlsCache()->directory($grant->id, 1));
    }

    public function testSeekReplacesTheRunningProcess(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();

        $this->assertTrue(Services::grants()->seek($grant->id, 47_000));
        $this->supervisor->tick();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertCount(2, $this->launcher->processes);
        $this->assertContains('46.140', $this->launcher->commands[1], 'starts at the keyframe before the target');
        $this->assertDirectoryDoesNotExist(Services::hlsCache()->directory($grant->id, 1));
        $state = Services::grants()->state($grant->id);
        $this->assertSame(2, (int) $state['generation']);
        $this->assertSame(46_000, (int) $state['actual_offset_ms']);
    }

    public function testDirectGrantsCannotSeek(): void
    {
        $grant = Services::grants()->issue('main', 'a.mp4');

        $this->assertFalse(Services::grants()->seek($grant->id, 1000));
    }

    public function testFailuresAreRecorded(): void
    {
        $crashes = $this->stream();
        $badAudio = Services::grants()->issue('main', 'a.mp4', mode: 'remux', audioStream: 9);

        $this->supervisor->tick();
        $this->launcher->processes[0]->finish(1);
        $this->supervisor->tick();

        $this->assertSame('failed', $this->streamStatus($crashes));
        $this->assertSame('failed', $this->streamStatus($badAudio));
        $this->assertStringContainsString('audio stream', Services::grants()->state($badAudio->id)['error']);
    }

    public function testOnlyOneVideoIsConvertedAtATimeAndOthersAreNotHeldUp(): void
    {
        $this->supervisor->applyTranscoding(new TranscodeSettings(true));
        $first  = $this->conversion();
        $second = $this->conversion();
        $remux  = $this->stream();

        $this->supervisor->tick();

        $this->assertSame('active', $this->streamStatus($first));
        $this->assertSame('created', $this->streamStatus($second));
        $this->assertSame('active', $this->streamStatus($remux));

        $this->launcher->processes[0]->finish(0);
        $this->supervisor->tick();

        $this->assertSame('active', $this->streamStatus($second));
    }

    public function testAFailingHardwareEncoderIsReplacedBySoftware(): void
    {
        $this->supervisor->applyTranscoding(new TranscodeSettings(true, encoder: VideoEncoder::Vaapi));
        $grant = $this->conversion();
        $this->supervisor->tick();
        $this->assertContains('h264_vaapi', $this->launcher->commands[0]);

        $this->launcher->processes[0]->finish(1);
        $this->supervisor->tick();
        $this->supervisor->tick();

        $this->assertContains('libx264', $this->launcher->commands[1]);
        $this->assertSame('active', $this->streamStatus($grant));

        // Software has no further fallback.
        $this->launcher->processes[1]->finish(1);
        $this->supervisor->tick();
        $this->assertSame('failed', $this->streamStatus($grant));
    }

    public function testNothingIsConvertedWhileTranscodingIsOff(): void
    {
        $grant = $this->conversion();

        $this->supervisor->tick();

        $this->assertSame([], $this->launcher->processes);
        $this->assertSame('failed', $this->streamStatus($grant));
    }

    public function testBootCleansUpAfterAnEarlierSupervisor(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();
        $directory = Services::hlsCache()->directory($grant->id, 1);

        $this->supervisor()->boot();

        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame('idle', $this->streamStatus($grant));
    }

    public function testShutdownStopsEveryProcess(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();

        $this->supervisor->shutdown();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertSame(0, $this->supervisor->runningCount());
        $this->assertSame('idle', $this->streamStatus($grant));
    }

    public function testNothingStartsWhenTheCacheIsFull(): void
    {
        $this->stream();

        $this->supervisor(cacheLimit: 0)->tick();

        $this->assertCount(0, $this->launcher->processes);
    }

    public function testRunningStreamsAreStoppedAtTheHardCacheLimit(): void
    {
        $this->supervisor = $this->supervisor(cacheLimit: 100, hardLimit: 200);
        $small            = $this->stream();
        $large            = $this->stream();
        $this->supervisor->tick();
        $this->produce($small, 50);
        $this->produce($large, 500);

        $this->supervisor->tick();

        $this->assertFalse($this->launcher->processes[0]->stopped);
        $this->assertTrue($this->launcher->processes[1]->stopped);
        $this->assertSame('active', $this->streamStatus($small));
        $this->assertSame('failed', $this->streamStatus($large));
        $this->assertStringContainsString('cache is full', Services::grants()->state($large->id)['error']);
    }

    public function testUnusedFinishedFilesMakeRoomForANewStream(): void
    {
        $this->supervisor = $this->supervisor(cacheLimit: 100);
        $finished         = $this->stream();
        $this->supervisor->tick();
        $this->produce($finished, 150);
        $this->launcher->processes[0]->finish(0);
        $this->supervisor->tick();
        $next = $this->stream();

        $this->supervisor->tick();
        $this->assertSame('created', $this->streamStatus($next), 'the finished stream was requested just now');

        $this->advance('90 seconds');
        $this->touchGrant($next);
        $this->supervisor->tick();

        $this->assertSame('idle', $this->streamStatus($finished));
        $this->assertDirectoryDoesNotExist(Services::hlsCache()->directory($finished->id, 1));
        $this->assertSame('active', $this->streamStatus($next));
    }

    public function testStreamWithoutOutputIsStoppedAsFailed(): void
    {
        $this->supervisor = $this->supervisor(stall: 60);
        $grant            = $this->stream();
        $this->supervisor->tick();

        $this->advance('59 seconds');
        $this->produce($grant, 10);
        $this->supervisor->tick();
        $this->advance('59 seconds');
        $this->touchGrant($grant);
        $this->supervisor->tick();
        $this->assertSame('active', $this->streamStatus($grant), 'output restarts the clock');

        $this->advance('1 second');
        $this->supervisor->tick();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertSame('failed', $this->streamStatus($grant));
        $this->assertStringContainsString('no output', Services::grants()->state($grant->id)['error']);
    }

    public function testProcessThatWillNotDieKeepsItsSlot(): void
    {
        $stuck = $this->stream();
        $this->stream();
        $this->supervisor->tick();
        $this->launcher->processes[0]->unkillable = true;
        Services::grants()->revoke($stuck->id);
        $waiting = $this->stream();

        $this->supervisor->tick();

        $this->assertSame(2, $this->supervisor->runningCount());
        $this->assertSame('created', $this->streamStatus($waiting));

        $this->launcher->processes[0]->unkillable = false;
        $this->supervisor->tick();

        $this->assertSame('active', $this->streamStatus($waiting));
    }

    public function testNothingStartsForAGrantRevokedWhileTheFileIsProbed(): void
    {
        $grant                   = $this->stream();
        $this->inspector->during = static fn () => Services::grants()->revoke($grant->id);

        $this->supervisor->tick();
        $this->supervisor->tick();

        $this->assertCount(0, $this->launcher->processes);
        $this->assertSame('stopped', $this->streamStatus($grant));
    }

    public function testNothingStartsOnceAStopWasRequested(): void
    {
        $this->stream();
        $this->supervisor->requestStop();

        $this->supervisor->tick();

        $this->assertCount(0, $this->launcher->processes);
    }

    public function testDeletedSessionLosesItsProcessAndFiles(): void
    {
        $running  = $this->stream();
        $finished = $this->stream();
        $this->supervisor->tick();
        $this->launcher->processes[1]->finish(0);
        $this->supervisor->tick();
        Database::connect()->table('playback_sessions')->whereIn('id', [$running->id, $finished->id])->delete();

        $this->supervisor->tick();

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertSame([], Services::hlsCache()->sessionIds());
    }

    public function testShutdownStopsEveryProcessWhenTheDatabaseFails(): void
    {
        $this->stream();
        $this->stream();
        $this->supervisor->tick();
        $db = Database::connect();
        $db->query('ALTER TABLE playback_sessions RENAME TO playback_sessions_away');

        try {
            $this->supervisor->shutdown();
        } finally {
            $db->query('ALTER TABLE playback_sessions_away RENAME TO playback_sessions');
        }

        $this->assertTrue($this->launcher->processes[0]->stopped);
        $this->assertTrue($this->launcher->processes[1]->stopped);
        $this->assertSame([], Services::hlsCache()->sessionIds());
    }

    private function produce(IssuedGrant $grant, int $bytes): void
    {
        file_put_contents(Services::hlsCache()->directory($grant->id, 1) . '/seg00000.m4s', str_repeat('x', $bytes));
    }

    private function touchGrant(IssuedGrant $grant): void
    {
        Database::connect()->table('playback_sessions')->where('id', $grant->id)
            ->update(['last_seen_at' => gmdate('Y-m-d H:i:sP', Time::now('UTC')->getTimestamp())]);
    }

    private function stream(): IssuedGrant
    {
        return Services::grants()->issue('main', 'a.mp4', mode: 'remux');
    }

    private function conversion(): IssuedGrant
    {
        return Services::grants()->issue('main', 'a.mp4', mode: 'video_transcode');
    }

    private function streamStatus(IssuedGrant $grant): string
    {
        return Services::grants()->state($grant->id)['status'];
    }

    private function supervisor(int $cacheLimit = PHP_INT_MAX, int $hardLimit = PHP_INT_MAX, int $stall = 3600): StreamSupervisor
    {
        return new StreamSupervisor(
            Database::connect(),
            new MediaPathResolver('main:' . $this->root),
            $this->inspector,
            $this->launcher,
            new FfmpegCommand('ffmpeg', 0, 0),
            Services::hlsCache(),
            2,
            90,
            1800,
            14400,
            $cacheLimit,
            $hardLimit,
            $stall,
            new OrphanReaper(Services::hlsCache()->basePath()),
        );
    }
}
