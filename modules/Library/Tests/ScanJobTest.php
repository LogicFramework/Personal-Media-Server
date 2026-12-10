<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use App\Database\Dialect;
use Config\Services;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobOutcome;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Services\Worker;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Jobs\ScheduleScansJob;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Services\LibraryException;
use Modules\Library\Tests\Support\LibraryTestCase;

/**
 * Scans as jobs, manual and scheduled (LIB-09).
 *
 * @internal
 */
final class ScanJobTest extends LibraryTestCase
{
    private JobQueue $queue;
    private int $heartbeatInterval;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue             = service('jobQueue');
        $this->heartbeatInterval = config(Jobs::class)->heartbeatInterval;
        Services::injectMock('libraryScanner', $this->scanner());
    }

    protected function tearDown(): void
    {
        config(Jobs::class)->heartbeatInterval = $this->heartbeatInterval;
        Services::resetSingle('libraryScanner');
        parent::tearDown();
    }

    public function testTheModuleRegistersItsJobs(): void
    {
        $config = config(Jobs::class);

        $this->assertSame(ScanLibraryJob::class, $config->handlers[ScanLibraryJob::TYPE]);
        $this->assertSame(ScheduleScansJob::class, $config->handlers[ScheduleScansJob::TYPE]);
        $this->assertSame(ScheduleScansJob::TYPE, $config->schedule['library-scans']['type']);
    }

    public function testAWorkerRunsARequestedScan(): void
    {
        $this->file('movies/Film.mkv');
        $library = $this->library();

        $first  = $this->libraries->requestScan($library->id, ScanKind::Full);
        $second = $this->libraries->requestScan($library->id);

        $this->assertSame([true, false, $first->id], [$first->created, $second->created, $second->id]);
        $this->assertSame(JobStatus::Done, $this->work()?->status);
        $this->assertSame(['Film.mkv'], array_keys($this->rows()));
        $run = $this->db->table('scan_runs')->get()->getRowArray();
        $this->assertSame(['full', 'completed'], [$run['kind'], $run['status']]);
    }

    public function testACancelledScanStopsAndSaysSo(): void
    {
        $this->file('movies/a.mkv');
        $this->file('movies/b.mkv');
        $library = $this->library();
        $job     = $this->libraries->requestScan($library->id);

        config(Jobs::class)->heartbeatInterval = 0;
        $this->prober->before                  = fn () => $this->queue->cancel($job->id);

        $this->assertSame(JobStatus::Cancelled, $this->work()?->status);
        $this->assertSame('cancelled', $this->db->table('scan_runs')->get()->getRowArray()['status']);
        $this->assertCount(1, $this->prober->probed);
    }

    public function testAStoppingWorkerHandsTheScanBack(): void
    {
        $this->file('movies/a.mkv');
        $library = $this->library();
        $job     = $this->libraries->requestScan($library->id);

        $this->assertSame(JobStatus::Queued, $this->work(stopping: true)?->status);
        $this->assertSame(0, $this->queue->find($job->id)->attempts);
    }

    public function testAnInvalidPayloadFailsAtOnce(): void
    {
        $this->queue->push(ScanLibraryJob::TYPE, ['library_id' => 'x']);

        $this->assertSame(JobStatus::Failed, $this->work()?->status);
    }

    public function testQueuesScansThatAreDue(): void
    {
        $due = $this->libraries->create('Due', LibraryKind::Movies, 60);
        $this->libraries->create('Manual', LibraryKind::Movies);
        $disabled = $this->libraries->create('Disabled', LibraryKind::Movies, 60);
        $this->db->table('libraries')->where('id', $disabled->id)->update(['enabled' => false]);

        $this->assertSame([$due->id], $this->libraries->enqueueDueScans());
        $this->assertSame([], $this->libraries->enqueueDueScans());
        $this->work();

        // It has just run.
        $this->assertSame([], $this->libraries->enqueueDueScans());
        $this->db->query('UPDATE ' . $this->db->prefixTable('scan_runs') . ' SET started_at = ' . Dialect::of($this->db)->nowMinus('minutes'), [61]);
        $this->queue->push(ScheduleScansJob::TYPE);

        $this->assertSame(JobStatus::Done, $this->work()?->status);
        $this->assertSame(1, $this->db->table('jobs')->where(['type' => ScanLibraryJob::TYPE, 'status' => 'queued'])->countAllResults());

        $this->expectException(LibraryException::class);
        $this->libraries->requestScan($disabled->id);
    }

    public function testOnlyListedFolderIdsConfirmThatAFolderIsEmpty(): void
    {
        $this->file('movies/Film.mkv');
        $library = $this->library();
        $this->scan($library);
        unlink($this->root . '/movies/Film.mkv');
        $folder = $this->libraries->folders($library->id)[0]->id;

        // "true" once meant every folder: a job still queued with it confirms nothing.
        $this->queue->push(ScanLibraryJob::TYPE, ['library_id' => $library->id, 'kind' => 'incremental', 'accept_empty' => true]);
        $this->assertSame(JobStatus::Done, $this->work()?->status);
        $this->assertSame('present', $this->rows()['Film.mkv']['status']);

        $this->libraries->requestScan($library->id, acceptEmpty: [$folder]);
        $this->assertSame(JobStatus::Done, $this->work()?->status);
        $this->assertSame('missing', $this->rows()['Film.mkv']['status']);
    }

    private function work(bool $stopping = false): ?JobOutcome
    {
        $worker = new Worker($this->queue, config(Jobs::class), $this->db);

        return $worker->runNext(['default'], static fn (): bool => $stopping);
    }
}
