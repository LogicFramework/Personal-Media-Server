<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\I18n\Time;
use Config\Database;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\Hls\OrphanReaper;
use Modules\Playback\Services\Hls\SupervisorLock;
use Modules\Playback\Services\Hls\SystemProcessRunner;
use Modules\Playback\Services\IssuedGrant;

/**
 * The real stream:supervise command with real FFmpeg, stopped, killed and
 * restarted. No FFmpeg may be left behind (T6.3).
 *
 * @internal
 */
final class SupervisorProcessTest extends PlaybackTestCase
{
    private const TIMEOUT = 30;

    private OrphanReaper $streams;

    /** @var list<resource> */
    private array $supervisors = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Other processes read the same rows and use the real clock.
        Time::setTestNow();
        $this->streams = new OrphanReaper(Services::hlsCache()->basePath());
        $this->execute([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=25', '-t', '120',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-g', '50', '-pix_fmt', 'yuv420p',
            'file:' . $this->root . '/long.mkv',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->supervisors as $supervisor) {
            if (proc_get_status($supervisor)['running']) {
                proc_terminate($supervisor, SIGKILL);
            }

            proc_close($supervisor);
        }

        $this->streams->reap();

        parent::tearDown();
    }

    public function testStoppingTheSupervisorStopsFfmpeg(): void
    {
        $supervisor = $this->supervise();
        $grant      = $this->streaming();

        proc_terminate($supervisor, SIGTERM);
        $this->waitForExit($supervisor);

        $this->assertSame([], $this->streams->find());
        $this->assertSame('idle', Services::grants()->state($grant->id)['status']);
        $this->assertSame([], Services::hlsCache()->sessionIds());
    }

    public function testKillingTheSupervisorKillsFfmpeg(): void
    {
        $supervisor = $this->supervise();
        $this->streaming();

        proc_terminate($supervisor, SIGKILL);

        $this->waitFor(fn (): bool => $this->streams->find() === [], 'FFmpeg outlived the supervisor');
    }

    public function testRestartKillsAnOrphanThatWasNeverRecorded(): void
    {
        // Without the kernel's help FFmpeg survives a killed supervisor.
        $first  = $this->supervise(['pms_setprivPath' => 'no-such-program']);
        $grant  = $this->streaming();
        $orphan = $this->streams->find();
        proc_terminate($first, SIGKILL);
        $this->waitForExit($first);
        $this->assertSame($orphan, $this->streams->find(), 'the orphan must exist for this test to mean anything');
        Database::connect()->table('playback_sessions')->where('id', $grant->id)->update(['process_id' => null]);

        $this->supervise();

        $this->waitFor(static fn (): bool => Services::grants()->state($grant->id)['status'] === 'idle', 'the session was not released');
        $this->assertSame([], $this->streams->find());
        $this->assertSame([], Services::hlsCache()->sessionIds());
    }

    public function testRepeatedKillAndRestartLeavesNothingBehind(): void
    {
        $grant = $this->issue();

        for ($round = 0; $round < 3; $round++) {
            $supervisor = $this->supervise();
            $this->waitFor(function () use ($grant): bool {
                // What the next request of a player does.
                Services::grants()->wake($grant->id);

                return Services::grants()->state($grant->id)['status'] === 'active' && count($this->streams->find()) === 1;
            }, 'the stream did not start exactly once');
            proc_terminate($supervisor, SIGKILL);
            $this->waitForExit($supervisor);
            $this->waitFor(fn (): bool => $this->streams->find() === [], 'FFmpeg outlived the supervisor');
        }
    }

    public function testRevocationStopsFfmpeg(): void
    {
        $this->supervise();
        $grant = $this->streaming();

        Services::grants()->revoke($grant->id);

        $this->waitFor(static fn (): bool => Services::grants()->state($grant->id)['status'] === 'stopped', 'not recorded');
        $this->assertSame([], $this->streams->find());
    }

    public function testOnlyOneSupervisorRunsAndAnOrphanDoesNotHoldTheLock(): void
    {
        $first = $this->supervise(['pms_setprivPath' => 'no-such-program']);
        $this->streaming();
        $orphan = $this->streams->find();
        $lock   = new SupervisorLock($this->base . '/cache/stream-supervisor.lock');

        $second = $this->supervise(wait: false);
        $this->waitForExit($second);

        $this->assertStringContainsString('already running', (string) file_get_contents($this->base . '/supervisor.log'));
        $this->assertSame($orphan, $this->streams->find(), 'the second one must not touch running streams');
        $this->assertFalse($lock->acquire());

        proc_terminate($first, SIGKILL);
        $this->waitForExit($first);

        $this->assertSame($orphan, $this->streams->find());
        $this->assertTrue($lock->acquire(), 'FFmpeg inherited the lock');
        $lock->release();
    }

    public function testProgramThatIgnoresTheStopRequestIsKilled(): void
    {
        $ready   = $this->base . '/ready';
        $process = (new SystemProcessRunner('setpriv'))->start(
            [PHP_BINARY, '-r', 'pcntl_signal(SIGTERM, SIG_IGN); touch($argv[1]); sleep(60);', $ready],
            $this->base . '/error.log',
        );
        $this->waitFor(static fn (): bool => is_file($ready), 'the program did not start');

        $process->stop();

        $this->assertFalse($process->isRunning());
        $this->assertSame(128 + SIGKILL, $process->exitCode());
    }

    public function testOnlyStreamWritersCountAsOrphans(): void
    {
        $playlist = Services::hlsCache()->basePath() . '/0b6f2f3e-1111-4222-8333-944444444444/1/index.m3u8';

        $this->assertTrue($this->streams->isStreamWriter(['ffmpeg', '-hls_segment_filename', 'x', $playlist]));
        $this->assertFalse($this->streams->isStreamWriter(['ffprobe', $playlist]));
        $this->assertFalse($this->streams->isStreamWriter(['ffmpeg', '-hls_segment_filename', 'x', '/elsewhere/index.m3u8']));
        $this->assertFalse($this->streams->isStreamWriter(['']));
    }

    /**
     * Starts "spark stream:supervise" against the test database and cache.
     *
     * @param array<string, string> $environment
     *
     * @return resource
     */
    private function supervise(array $environment = [], bool $wait = true)
    {
        $log = $this->base . '/supervisor.log';
        file_put_contents($log, '');
        $supervisor = proc_open(
            [PHP_BINARY, 'spark', 'stream:supervise', '--no-header'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            ROOTPATH,
            [
                ...getenv(),
                // The "testing" environment only boots inside PHPUnit.
                'CI_ENVIRONMENT' => 'development',
                ...$this->testDatabaseAsDefault(),
                'pms_mediaRoots'            => 'main:' . $this->root,
                'pms_cachePath'             => $this->base . '/cache',
                // Slow enough that FFmpeg is still working when it is killed.
                'pms_readRate'             => '1',
                'pms_readRateBurstSeconds' => '0',
                ...$environment,
            ],
        );
        $this->assertIsResource($supervisor);
        $this->supervisors[] = $supervisor;

        if ($wait) {
            $this->waitFor(static fn (): bool => str_contains((string) file_get_contents($log), 'started'), 'the supervisor did not start');
        }

        return $supervisor;
    }

    /**
     * The whole test connection, as the child's default group. Nothing may be
     * inherited from the surrounding "database_default_*" variables: CI sets
     * none, and the development stack points them at another database.
     *
     * @return array<string, string>
     */
    private function testDatabaseAsDefault(): array
    {
        $tests     = config(Database::class)->tests;
        $variables = [];

        foreach (['DSN', 'hostname', 'username', 'password', 'database', 'DBDriver', 'DBPrefix', 'port', 'charset'] as $key) {
            $variables['database_default_' . $key] = (string) $tests[$key];
        }

        return $variables;
    }

    private function issue(): IssuedGrant
    {
        return Services::grants()->issue('main', 'long.mkv', mode: 'remux');
    }

    /** A session with FFmpeg running, as far as both the table and the system know. */
    private function streaming(): IssuedGrant
    {
        $grant = $this->issue();
        $this->waitFor(
            fn (): bool => Services::grants()->state($grant->id)['status'] === 'active' && count($this->streams->find()) === 1,
            'the stream did not start',
        );

        return $grant;
    }

    /**
     * @param resource $supervisor
     */
    private function waitForExit($supervisor): void
    {
        $this->waitFor(static fn (): bool => ! proc_get_status($supervisor)['running'], 'the supervisor did not exit');
    }

    /**
     * @param callable(): bool $condition
     */
    private function waitFor(callable $condition, string $message): void
    {
        $deadline = microtime(true) + self::TIMEOUT;

        while (! $condition()) {
            if (microtime(true) >= $deadline) {
                $this->fail($message . "\n" . @file_get_contents($this->base . '/supervisor.log'));
            }

            usleep(100_000);
        }
    }

    /**
     * @param list<string> $command
     */
    private function execute(array $command): void
    {
        $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($handle), $errors);
    }
}
