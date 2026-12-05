<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Config\Database;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Hls\StreamSupervisor;
use Modules\Playback\Services\IssuedGrant;
use Modules\Playback\Services\MediaPathResolver;
use Modules\Playback\Tests\Support\FakeInspector;
use Modules\Playback\Tests\Support\FakeRunner;

/**
 * @internal
 */
final class StreamSupervisorTest extends PlaybackTestCase
{
    private FakeRunner $runner;
    private StreamSupervisor $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runner     = new FakeRunner();
        $this->supervisor = $this->supervisor();
    }

    public function testStartsPendingStreamsUpToTheLimit(): void
    {
        $first  = $this->stream();
        $second = $this->stream();
        $third  = $this->stream();
        Services::grants()->issue('main', 'a.mp4'); // Direct Play needs no process.

        $this->supervisor->tick();

        $this->assertCount(2, $this->runner->processes);
        $this->assertSame('active', $this->streamStatus($first));
        $this->assertSame('active', $this->streamStatus($second));
        $this->assertSame('created', $this->streamStatus($third));

        $this->runner->processes[0]->finish(0);
        $this->supervisor->tick();

        $this->assertSame('complete', $this->streamStatus($first));
        $this->assertSame('active', $this->streamStatus($third));
    }

    public function testRevocationKillsTheProcessAndRemovesTheCache(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();
        $directory = Services::hlsCache()->directory($grant->id, 1);
        $this->assertDirectoryExists($directory);

        Services::grants()->revoke($grant->id);
        $this->supervisor->tick();

        $this->assertTrue($this->runner->processes[0]->stopped);
        $this->assertDirectoryDoesNotExist($directory);
        $this->assertSame('stopped', $this->streamStatus($grant));
    }

    public function testIdleStreamIsStoppedAndRestartedByTheNextRequest(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();

        $this->advance('90 seconds');
        $this->supervisor->tick();

        $this->assertTrue($this->runner->processes[0]->stopped);
        $this->assertSame('idle', $this->streamStatus($grant));
        $this->supervisor->tick();
        $this->assertCount(1, $this->runner->processes);

        Services::grants()->wake($grant->id);
        $this->supervisor->tick();

        $this->assertCount(2, $this->runner->processes);
        $this->assertSame('active', $this->streamStatus($grant));
    }

    public function testFinishedStreamKeepsItsFilesForAWhile(): void
    {
        $grant = $this->stream();
        $this->supervisor->tick();
        $this->runner->processes[0]->finish(0);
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

        $this->assertTrue($this->runner->processes[0]->stopped);
        $this->assertCount(2, $this->runner->processes);
        $this->assertContains('46.001', $this->runner->commands[1], 'starts at the keyframe before the target');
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
        $this->runner->processes[0]->finish(1);
        $this->supervisor->tick();

        $this->assertSame('failed', $this->streamStatus($crashes));
        $this->assertSame('failed', $this->streamStatus($badAudio));
        $this->assertStringContainsString('audio stream', Services::grants()->state($badAudio->id)['error']);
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

        $this->assertTrue($this->runner->processes[0]->stopped);
        $this->assertSame(0, $this->supervisor->runningCount());
        $this->assertSame('idle', $this->streamStatus($grant));
    }

    public function testNothingStartsWhenTheCacheIsFull(): void
    {
        $this->stream();

        $this->supervisor(cacheLimit: 0)->tick();

        $this->assertCount(0, $this->runner->processes);
    }

    private function stream(): IssuedGrant
    {
        return Services::grants()->issue('main', 'a.mp4', mode: 'remux');
    }

    private function streamStatus(IssuedGrant $grant): string
    {
        return Services::grants()->state($grant->id)['status'];
    }

    private function supervisor(int $cacheLimit = PHP_INT_MAX): StreamSupervisor
    {
        return new StreamSupervisor(
            Database::connect(),
            new MediaPathResolver('main:' . $this->root),
            new FakeInspector(),
            $this->runner,
            new FfmpegCommand('ffmpeg', 0, 0),
            Services::hlsCache(),
            2,
            90,
            1800,
            14400,
            $cacheLimit,
        );
    }
}
