<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use InvalidArgumentException;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Tests\Support\JobsTestCase;

/**
 * @internal
 */
final class JobQueueTest extends JobsTestCase
{
    public function testPushedJobIsReservedWithItsPayload(): void
    {
        $pushed = $this->queue->push('test', ['path' => 'Filme/Ștefan?.mkv', 'ids' => [1, 2]]);

        $job = $this->queue->reserve();

        $this->assertTrue($pushed->created);
        $this->assertSame($pushed->id, $job?->id);
        // jsonb does not keep the order of keys.
        $this->assertEquals(['path' => 'Filme/Ștefan?.mkv', 'ids' => [1, 2]], $job->payload);
        $this->assertSame(JobStatus::Running, $job->status);
        $this->assertSame(1, $job->attempts);
        $this->assertNotNull($job->reservation);
        $this->assertNull($this->queue->reserve(), 'A running job must not be handed out again.');
    }

    public function testHigherPriorityRunsFirstThenOldest(): void
    {
        $first  = $this->queue->push('test')->id;
        $second = $this->queue->push('test')->id;
        $urgent = $this->queue->push('test', priority: 10)->id;

        $this->assertSame(
            [$urgent, $first, $second],
            [$this->queue->reserve()?->id, $this->queue->reserve()?->id, $this->queue->reserve()?->id],
        );
    }

    public function testDelayedJobWaits(): void
    {
        $id = $this->queue->push('test', delaySeconds: 60)->id;

        $this->assertNull($this->queue->reserve());

        $this->age($id, 61, 'available_at');

        $this->assertSame($id, $this->queue->reserve()?->id);
    }

    public function testQueuesAreSeparate(): void
    {
        $default = $this->queue->push('test')->id;
        $sources = $this->queue->push('test', queue: 'sources')->id;

        $this->assertSame($sources, $this->queue->reserve(['sources'])?->id);
        $this->assertNull($this->queue->reserve(['sources', 'other']));
        $this->assertSame($default, $this->queue->reserve(['sources', 'default'])?->id);
    }

    public function testInvalidJobsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->queue->push('test', maxAttempts: 0);
    }

    public function testDeduplicationWhileQueuedOrRunning(): void
    {
        $first = $this->queue->push('test', dedupeKey: 'scan:1');
        $again = $this->queue->push('test', dedupeKey: 'scan:1');
        $other = $this->queue->push('test', dedupeKey: 'scan:2');

        $this->assertFalse($again->created);
        $this->assertSame($first->id, $again->id);
        $this->assertTrue($other->created);

        $job = $this->queue->reserve();
        $this->assertFalse($this->queue->push('test', dedupeKey: 'scan:1')->created, 'Still active while running.');

        $this->queue->complete($job);
        $this->assertTrue($this->queue->push('test', dedupeKey: 'scan:1')->created, 'A finished job frees its key.');
    }

    public function testDeduplicationCoversQueues(): void
    {
        $first = $this->queue->push('test', dedupeKey: 'scan:1');

        $this->assertSame($first->id, $this->queue->push('test', queue: 'sources', dedupeKey: 'scan:1')->id);
    }

    public function testFailureIsRetriedWithGrowingDelayThenFails(): void
    {
        $id = $this->queue->push('test')->id;

        $this->assertSame(JobStatus::Queued, $this->queue->fail($this->queue->reserve(), 'first'));
        $this->assertEqualsWithDelta(30, $this->secondsUntilAvailable($id), 2);
        $this->assertNull($this->queue->reserve(), 'Back-off must delay the retry.');

        $this->age($id, 31, 'available_at');
        $this->assertSame(JobStatus::Queued, $this->queue->fail($this->queue->reserve(), 'second'));
        $this->assertEqualsWithDelta(60, $this->secondsUntilAvailable($id), 2);

        $this->age($id, 61, 'available_at');
        $this->assertSame(JobStatus::Failed, $this->queue->fail($this->queue->reserve(), 'third'));
        $this->assertSame(3, $this->job($id)->attempts);
        $this->assertSame('third', $this->job($id)->error);
    }

    public function testRetryDelayIsCapped(): void
    {
        $this->assertSame(30, $this->queue->retryDelay(1));
        $this->assertSame(240, $this->queue->retryDelay(4));
        $this->assertSame(3600, $this->queue->retryDelay(8));
        $this->assertSame(3600, $this->queue->retryDelay(1000));
    }

    public function testPermanentFailureIsNotRetried(): void
    {
        $this->queue->push('test');

        $this->assertSame(JobStatus::Failed, $this->queue->fail($this->queue->reserve(), 'gone', permanent: true));
    }

    public function testErrorTextIsMadeSafeForTheDatabase(): void
    {
        $id = $this->queue->push('test')->id;

        $this->queue->fail($this->queue->reserve(), "bad \xff byte \0 " . str_repeat('ă', 3000), permanent: true);

        $this->assertSame(2000, mb_strlen((string) $this->job($id)->error));
    }

    public function testQueuedJobIsCancelledAtOnce(): void
    {
        $id = $this->queue->push('test', dedupeKey: 'scan:1')->id;

        $this->assertTrue($this->queue->cancel($id));
        $this->assertSame(JobStatus::Cancelled, $this->job($id)->status);
        $this->assertNull($this->queue->reserve());
        $this->assertFalse($this->queue->cancel($id));
        $this->assertTrue($this->queue->push('test', dedupeKey: 'scan:1')->created);
    }

    public function testCancellingARunningJobOnlyAsks(): void
    {
        $id  = $this->queue->push('test')->id;
        $job = $this->queue->reserve();

        $this->assertFalse($this->queue->heartbeat($job));
        $this->assertTrue($this->queue->cancel($id));
        $this->assertSame(JobStatus::Running, $this->job($id)->status);
        $this->assertTrue($this->queue->heartbeat($job));
        $this->assertSame(JobStatus::Cancelled, $this->queue->fail($job, 'boom'), 'A cancelled job is not retried.');
    }

    public function testHeartbeatStoresProgress(): void
    {
        $id  = $this->queue->push('test')->id;
        $job = $this->queue->reserve();

        $this->queue->heartbeat($job, 40);
        $this->queue->heartbeat($job);

        $this->assertSame(40, $this->job($id)->progress);
    }

    public function testRetryQueuesAFailedJobAgain(): void
    {
        $id = $this->queue->push('test', maxAttempts: 1)->id;
        $this->queue->fail($this->queue->reserve(), 'boom');

        $this->assertTrue($this->queue->retry($id));

        $job = $this->job($id);
        $this->assertSame(JobStatus::Queued, $job->status);
        $this->assertSame(0, $job->attempts);
        $this->assertNull($job->error);
        $this->assertFalse($this->queue->retry($id), 'Only failed and cancelled jobs can be retried.');
    }

    public function testRetryRespectsDeduplication(): void
    {
        $old = $this->queue->push('test', dedupeKey: 'scan:1')->id;
        $this->queue->cancel($old);
        $this->queue->push('test', dedupeKey: 'scan:1');

        $this->assertFalse($this->queue->retry($old));
        $this->assertSame(JobStatus::Cancelled, $this->job($old)->status);
    }

    public function testRetryLosingARaceForTheKeyIsRefused(): void
    {
        $old = $this->queue->push('test', dedupeKey: 'scan:1')->id;
        $this->queue->cancel($old);

        // Stands in for a push committed after retry() looked for an active twin:
        // the twin appears while the row is being updated.
        $table = $this->db->prefixTable('jobs');
        $this->db->query(
            "CREATE FUNCTION pms_test_twin() RETURNS trigger LANGUAGE plpgsql AS \$\$
             BEGIN
                 INSERT INTO {$table} (type, max_attempts, dedupe_key) VALUES ('test', 1, OLD.dedupe_key);
                 RETURN NEW;
             END \$\$",
        );

        try {
            $this->db->query(
                "CREATE TRIGGER pms_test_twin BEFORE UPDATE ON {$table}
                 FOR EACH ROW EXECUTE FUNCTION pms_test_twin()",
            );

            $this->assertFalse($this->queue->retry($old));
            $this->assertSame(JobStatus::Cancelled, $this->job($old)->status);
        } finally {
            $this->db->query('DROP FUNCTION pms_test_twin() CASCADE');
        }
    }

    public function testStaleRunningJobIsRecovered(): void
    {
        $id   = $this->queue->push('test')->id;
        $dead = $this->queue->reserve();

        $this->assertSame(0, $this->queue->recoverStale(), 'A fresh job is left alone.');

        $this->age($id, 301, 'heartbeat_at');
        $this->assertSame(1, $this->queue->recoverStale());
        $this->assertSame(JobStatus::Queued, $this->job($id)->status);
        $this->assertNotNull($this->job($id)->error);

        $taken = $this->queue->reserve();
        $this->assertSame(2, $taken->attempts);

        // The first worker comes back to life: nothing it does counts any more.
        $this->assertNull($this->queue->heartbeat($dead, 99));
        $this->assertNull($this->queue->complete($dead));
        $this->assertNull($this->queue->fail($dead, 'late'));
        $this->assertNull($this->queue->release($dead));
        $this->assertSame(JobStatus::Running, $this->job($id)->status);
        $this->assertSame(JobStatus::Done, $this->queue->complete($taken));
    }

    public function testStaleJobWithoutAttemptsLeftFails(): void
    {
        $id = $this->queue->push('test', maxAttempts: 1)->id;
        $this->queue->reserve();
        $this->age($id, 301, 'heartbeat_at');

        $this->queue->recoverStale();

        $this->assertSame(JobStatus::Failed, $this->job($id)->status);
    }

    public function testStaleJobWithCancelRequestIsCancelled(): void
    {
        $id = $this->queue->push('test')->id;
        $this->queue->reserve();
        $this->queue->cancel($id);
        $this->age($id, 301, 'heartbeat_at');

        $this->queue->recoverStale();

        $this->assertSame(JobStatus::Cancelled, $this->job($id)->status);
    }

    public function testReleaseDoesNotUseAnAttempt(): void
    {
        $id = $this->queue->push('test')->id;

        $this->assertSame(JobStatus::Queued, $this->queue->release($this->queue->reserve()));
        $this->assertSame(0, $this->job($id)->attempts);
        $this->assertSame($id, $this->queue->reserve()?->id);
    }

    public function testPruningKeepsRecentAndActiveJobs(): void
    {
        $oldDone = $this->queue->push('test')->id;
        $this->queue->complete($this->queue->reserve());
        $newDone = $this->queue->push('test')->id;
        $this->queue->complete($this->queue->reserve());
        $recentFailure = $this->queue->push('test')->id;
        $this->queue->fail($this->queue->reserve(), 'boom', permanent: true);
        $oldFailure = $this->queue->push('test')->id;
        $this->queue->fail($this->queue->reserve(), 'boom', permanent: true);
        $oldQueued = $this->queue->push('test')->id;

        $day = 86400;
        $this->age($oldDone, 8 * $day, 'updated_at');
        $this->age($recentFailure, 8 * $day, 'updated_at');
        $this->age($oldFailure, 31 * $day, 'updated_at');
        $this->age($oldQueued, 90 * $day, 'updated_at');

        $this->assertSame(2, $this->queue->prune());
        $this->assertNull($this->queue->find($oldDone));
        $this->assertNull($this->queue->find($oldFailure));
        $this->assertNotNull($this->queue->find($newDone));
        $this->assertNotNull($this->queue->find($recentFailure));
        $this->assertNotNull($this->queue->find($oldQueued));
    }
}
