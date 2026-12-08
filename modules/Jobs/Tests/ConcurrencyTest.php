<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use Modules\Jobs\Services\DedicatedConnection;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Tests\Support\JobsTestCase;

/**
 * Real concurrency: second connections and second processes.
 *
 * @internal
 */
final class ConcurrencyTest extends JobsTestCase
{
    private const BARRIER = 726_001;

    /**
     * @var list<resource>
     */
    private array $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }

            proc_close($process);
        }

        $this->processes = [];

        parent::tearDown();
    }

    public function testLockedJobIsSkippedWithoutWaiting(): void
    {
        $this->requirePostgres();
        $first  = $this->queue->push('test')->id;
        $second = $this->queue->push('test')->id;

        $holderDb = DedicatedConnection::open('test-holder');
        $holder   = new JobQueue($holderDb, $this->config);
        $otherDb  = DedicatedConnection::open('test-other');
        $other    = new JobQueue($otherDb, $this->config);
        $this->assertNotSame($this->backend($holderDb), $this->backend($otherDb), 'Two server connections.');
        $this->assertNotSame($this->backend($this->db), $this->backend($holderDb));
        // Fails the test instead of hanging it, should a reservation ever block.
        $otherDb->query("SET lock_timeout = '2s'");

        $holderDb->transBegin();

        try {
            $this->assertSame($first, $holder->reserve()?->id);
            $this->assertSame($second, $other->reserve()?->id);
            $this->assertNull($other->reserve());
        } finally {
            $holderDb->transRollback();
        }

        $this->assertSame($first, $other->reserve()?->id, 'Rolled back: the job is free again.');
    }

    /**
     * SQLite: one writer at a time, claims wait for their turn instead of failing.
     */
    public function testParallelWorkersNeverShareAJobOnSqlite(): void
    {
        if (! Dialect::of($this->db)->isSqlite()) {
            $this->markTestSkipped('SQLite only.');
        }

        $ids = [];

        for ($i = 0; $i < 200; $i++) {
            $ids[] = $this->queue->push('test')->id;
        }

        $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-barrier-' . bin2hex(random_bytes(6));
        $workers = [];

        try {
            for ($i = 0; $i < 4; $i++) {
                $workers[] = $this->start('reserve', $barrier);
            }

            foreach ($workers as $pipes) {
                $this->assertSame("ready
", fgets($pipes[1]));
            }
        } finally {
            touch($barrier);
        }

        $taken   = [];
        $busiest = 0;

        foreach ($workers as $pipes) {
            $output = (string) stream_get_contents($pipes[1]);
            $lines  = array_filter(explode("
", $output), static fn (string $line): bool => $line !== '');

            foreach ($lines as $line) {
                $this->assertMatchesRegularExpression('/^\d+$/', $line, 'A worker reported an error: ' . $output);
            }

            $own     = array_map(intval(...), $lines);
            $busiest = max($busiest, count($own));
            $taken   = [...$taken, ...$own];
        }

        unlink($barrier);
        sort($taken);
        $this->assertSame($ids, $taken, 'Every job exactly once, and no "database is locked".');
        $this->assertLessThan(200, $busiest, 'The work must have been shared.');
        $this->assertSame(200, $this->db->table('jobs')->where(['status' => 'done', 'attempts' => 1])->countAllResults());
    }

    public function testParallelWorkersNeverShareAJob(): void
    {
        $this->requirePostgres();
        $ids = [];

        for ($i = 0; $i < 200; $i++) {
            $ids[] = $this->queue->push('test')->id;
        }

        $this->db->query('SELECT pg_advisory_lock(?)', [self::BARRIER]);
        $workers = [];

        try {
            for ($i = 0; $i < 4; $i++) {
                $workers[] = $this->start('reserve', (string) self::BARRIER);
            }

            foreach ($workers as $pipes) {
                $this->assertSame("ready\n", fgets($pipes[1]));
            }

            $this->waitFor(fn (): bool => (int) $this->db->query(
                "SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted AND objid = ?",
                [self::BARRIER],
            )->getRow()->n === 4);
        } finally {
            $this->db->query('SELECT pg_advisory_unlock(?)', [self::BARRIER]);
        }

        $taken   = [];
        $busiest = 0;

        foreach ($workers as $pipes) {
            $own     = array_map(intval(...), array_filter(explode("\n", (string) stream_get_contents($pipes[1]))));
            $busiest = max($busiest, count($own));
            $taken   = [...$taken, ...$own];
        }

        sort($taken);
        $this->assertSame($ids, $taken, 'Every job exactly once.');
        $this->assertLessThan(200, $busiest, 'The work must have been shared.');
        $this->assertSame(200, $this->db->table('jobs')->where(['status' => 'done', 'attempts' => 1])->countAllResults());
    }

    public function testTerminationSignalLetsTheCurrentJobFinish(): void
    {
        $this->requireSignals();
        $first  = $this->queue->push('slow', ['milliseconds' => 1500])->id;
        $second = $this->queue->push('slow', ['milliseconds' => 1500])->id;

        [$pipes, $process] = $this->startWorker();
        $this->waitFor(fn (): bool => $this->job($first)->status === JobStatus::Running);
        proc_terminate($process, SIGTERM);

        [$exitCode, $output] = $this->finish($pipes, $process);

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Worker stopped.', $output);
        $this->assertSame(JobStatus::Done, $this->job($first)->status);
        $this->assertSame(JobStatus::Queued, $this->job($second)->status);
    }

    public function testTerminationSignalHandsBackAnInterruptibleJob(): void
    {
        $this->requireSignals();
        $id = $this->queue->push('slow', ['milliseconds' => 30_000, 'interruptible' => true])->id;

        [$pipes, $process] = $this->startWorker();
        $this->waitFor(fn (): bool => $this->job($id)->status === JobStatus::Running);
        proc_terminate($process, SIGINT);

        [$exitCode, $output] = $this->finish($pipes, $process);

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(JobStatus::Queued, $this->job($id)->status);
        $this->assertSame(0, $this->job($id)->attempts);
    }

    public function testIdleWorkerStopsOnSignal(): void
    {
        $this->requireSignals();
        $id = $this->queue->push('slow', ['milliseconds' => 0], queue: 'second')->id;

        [$pipes, $process] = $this->startWorker('--queue', 'first,second', '--sleep', '60');
        $this->waitFor(fn (): bool => $this->job($id)->status === JobStatus::Done);
        usleep(300_000);
        $started = microtime(true);
        proc_terminate($process, SIGTERM);
        [$exitCode, $output] = $this->finish($pipes, $process);

        $this->assertSame(0, $exitCode, $output);
        $this->assertLessThan(10, microtime(true) - $started);
    }

    /**
     * @return array<int, resource> the pipes of the started process
     */
    private function start(string ...$arguments): array
    {
        // An argument array: no shell between the test and the process.
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Support/process.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->processes[] = $process;

        return $pipes;
    }

    /**
     * @return array{0: array<int, resource>, 1: resource}
     */
    private function startWorker(string ...$options): array
    {
        $pipes = $this->start('work', ...$options);

        return [$pipes, $this->processes[array_key_last($this->processes)]];
    }

    /**
     * Waits for the process to end, without hanging should it not.
     *
     * @param array<int, resource> $pipes
     * @param resource             $process
     *
     * @return array{0: int, 1: string} exit code and output
     */
    private function finish(array $pipes, $process): array
    {
        $this->waitFor(static function () use ($process, &$status): bool {
            $status = proc_get_status($process);

            return ! $status['running'];
        });

        return [$status['exitcode'], (string) stream_get_contents($pipes[1])];
    }

    private function waitFor(callable $condition): void
    {
        $deadline = microtime(true) + 20;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail('Timed out waiting.');
            }

            usleep(20_000);
        }
    }

    private function backend(BaseConnection $db): int
    {
        return (int) $db->query('SELECT pg_backend_pid() AS pid')->getRow()->pid;
    }

    private function requirePostgres(): void
    {
        if (Dialect::of($this->db)->isSqlite()) {
            $this->markTestSkipped('Row locks and advisory locks are PostgreSQL; SQLite has its own test.');
        }
    }

    private function requireSignals(): void
    {
        if (! extension_loaded('pcntl') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Signals need pcntl.');
        }
    }
}
