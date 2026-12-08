<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use App\Database\Dialect;
use App\Database\SqliteBaseline;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Checks\DatabaseCheck;
use Modules\Admin\Health\Checks\ProcessesCheck;
use Modules\Admin\Health\Status;
use Modules\Admin\Tests\Support\HealthTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\Scheduler;
use Modules\Jobs\Services\WorkerPresence;
use Modules\Playback\Services\Hls\SupervisorLock;

/**
 * The database and the background processes, against the test database.
 *
 * @internal
 */
final class DatabaseChecksTest extends HealthTestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Jobs';

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lockPath = sys_get_temp_dir() . '/pms-doctor-' . bin2hex(random_bytes(8)) . '.lock';
    }

    protected function tearDown(): void
    {
        foreach ([$this->lockPath, $this->lockPath . '.worker'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testAMigratedDatabasePasses(): void
    {
        $results = (new DatabaseCheck(fn () => $this->db))->run();

        $statuses = $this->statuses($results);
        $this->assertSame(Status::Ok, $statuses[lang('Admin.doctor.database.connection')]);
        $this->assertSame(Status::Ok, $statuses[lang('Admin.doctor.database.schema')]);

        if (SqliteBaseline::isSqlite($this->db)) {
            $this->assertSame(Status::Ok, $statuses[lang('Admin.doctor.database.file')]);
            $this->assertContains($statuses[lang('Admin.doctor.database.space')], [Status::Ok, Status::Warning]);
            $this->assertSame(Status::Ok, $statuses[lang('Admin.doctor.database.version')]);

            return;
        }

        // Whether the extensions are created depends on the installation.
        $this->assertContains($statuses[lang('Admin.doctor.database.extension', ['pg_trgm'])], [Status::Ok, Status::Warning]);
    }

    public function testSqliteReportsItsFileAndJournalMode(): void
    {
        if (! SqliteBaseline::isSqlite($this->db)) {
            $this->markTestSkipped('SQLite only.');
        }

        $statuses = $this->statuses((new DatabaseCheck(fn () => $this->db))->run());

        $this->assertArrayHasKey(lang('Admin.doctor.database.journal'), $statuses);
        $this->assertArrayNotHasKey(lang('Admin.doctor.database.extension', ['pg_trgm']), $statuses);
    }

    public function testAnUnreachableDatabaseFailsWithoutRepeatingTheError(): void
    {
        $results = (new DatabaseCheck(static fn () => throw new DatabaseException('password=hunter2-secret')))->run();

        $this->assertSame([(string) lang('Admin.doctor.database.connection') => Status::Failed], $this->statuses($results));
        $this->assertStringNotContainsString('hunter2', $this->text($results));
    }

    public function testFindsNothingRunningAndCreatesNoLockFile(): void
    {
        $statuses = $this->statuses($this->processes($this->schedule())->run());

        $this->assertSame([Status::Failed], array_values(array_unique($statuses, SORT_REGULAR)));
        $this->assertFileDoesNotExist($this->lockPath);
    }

    public function testSeesAWorkerASupervisorAndARecentScheduledJob(): void
    {
        $config     = $this->schedule();
        $supervisor = new SupervisorLock($this->lockPath);
        (new WorkerPresence($config))->beat();
        $this->assertTrue($supervisor->acquire());
        (new Scheduler($this->db, new JobQueue($this->db, $config), $config))->enqueueDue();

        try {
            $results = $this->processes($config)->run();

            $this->assertSame([Status::Ok], array_values(array_unique($this->statuses($results), SORT_REGULAR)));
        } finally {
            $supervisor->release();
        }
    }

    public function testARunningJobWithAHeartbeatShowsTheWorkerWithoutAFile(): void
    {
        $config = $this->schedule();
        $queue  = new JobQueue($this->db, $config);
        $queue->push('test');
        $queue->reserve(['default']);

        $this->assertSame(Status::Ok, $this->processes($config)->run()[0]->status);
    }

    public function testAStaleFileMeansNoWorker(): void
    {
        $config = $this->schedule();
        touch($config->presenceFile, time() - 3600);

        $this->assertSame(Status::Failed, $this->processes($config)->run()[0]->status);
    }

    public function testAReleasedLockMeansNoSupervisor(): void
    {
        $supervisor = new SupervisorLock($this->lockPath);
        $supervisor->acquire();
        $supervisor->release();

        $this->assertFalse((new SupervisorLock($this->lockPath))->isHeld());
        // Looking leaves the lock free for the next supervisor.
        $this->assertTrue($supervisor->acquire());
        $supervisor->release();
    }

    public function testAnOldScheduledJobMeansTheSchedulerStopped(): void
    {
        $config = $this->schedule();
        (new Scheduler($this->db, new JobQueue($this->db, $config), $config))->enqueueDue();
        $table = $this->db->prefixTable('jobs');
        $this->db->query("UPDATE {$table} SET created_at = " . Dialect::of($this->db)->nowMinus('seconds'), [3600]);

        // Still waiting: the scheduler would not enqueue another one.
        $this->assertSame(Status::Warning, $this->scheduler($config)->status);

        $this->db->query("UPDATE {$table} SET status = 'done'");

        $this->assertSame(Status::Failed, $this->scheduler($config)->status);
    }

    public function testNothingToScheduleIsSkipped(): void
    {
        $config           = new Jobs();
        $config->schedule = [];

        $this->assertSame(Status::Skipped, $this->scheduler($config)->status);
    }

    private function scheduler(Jobs $config): CheckResult
    {
        return $this->processes($config)->run()[2];
    }

    private function processes(Jobs $config): ProcessesCheck
    {
        return new ProcessesCheck(fn () => $this->db, new SupervisorLock($this->lockPath), $config);
    }

    private function schedule(): Jobs
    {
        $config               = new Jobs();
        $config->presenceFile = $this->lockPath . '.worker';
        $config->schedule = [
            'slow' => ['type' => 'test', 'everyMinutes' => 1440],
            'fast' => ['type' => 'test', 'everyMinutes' => 5],
        ];

        return $config;
    }
}
