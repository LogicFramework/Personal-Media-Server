<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use App\Database\Dialect;
use Modules\Jobs\Services\DedicatedConnection;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobOutcome;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Services\Worker;
use Modules\Jobs\Tests\Support\JobsTestCase;
use Modules\Jobs\Tests\Support\ScriptedHandler;
use RuntimeException;

/**
 * @internal
 */
final class WorkerTest extends JobsTestCase
{
    private Worker $worker;
    private bool $stop = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stop = false;
        // As in jobs:work: the worker's own connection beside the handlers' one.
        $this->worker = new Worker(
            new JobQueue(DedicatedConnection::open('test-worker'), $this->config),
            $this->config,
            $this->db,
        );
    }

    public function testSuccessfulJobIsDone(): void
    {
        $id = $this->queue->push('test', ['n' => 1])->id;

        $this->assertSame(JobStatus::Done, $this->runNext()?->status);
        $this->assertSame([['n' => 1]], ScriptedHandler::$payloads);
        $this->assertSame(100, $this->job($id)->progress);
        $this->assertNull($this->runNext());
    }

    public function testExceptionSchedulesARetry(): void
    {
        $id                      = $this->queue->push('test')->id;
        ScriptedHandler::$script = static fn () => throw new RuntimeException('disk busy');

        $this->assertSame(JobStatus::Queued, $this->runNext()?->status);
        $this->assertSame('RuntimeException: disk busy', $this->job($id)->error);
    }

    public function testPermanentFailureFailsAtOnce(): void
    {
        $this->queue->push('test');
        ScriptedHandler::$script = static fn () => throw new PermanentJobFailure('no such file');

        $this->assertSame(JobStatus::Failed, $this->runNext()?->status);
    }

    public function testUnknownTypeFails(): void
    {
        $id = $this->queue->push('nobody')->id;

        $this->assertSame(JobStatus::Failed, $this->runNext()?->status);
        $this->assertStringContainsString('No handler', (string) $this->job($id)->error);
    }

    public function testRunningHandlerNoticesCancellation(): void
    {
        $id       = $this->queue->push('test')->id;
        $finished = false;

        ScriptedHandler::$script = function (array $payload, JobContext $context) use (&$finished): void {
            $context->progress(10);
            $this->queue->cancel($context->job->id);
            $context->heartbeat();
            $finished = true;
        };

        $this->assertSame(JobStatus::Cancelled, $this->runNext()?->status);
        $this->assertFalse($finished);
        $this->assertSame(10, $this->job($id)->progress);
    }

    public function testProgressIsVisibleWhileTheHandlerHoldsATransaction(): void
    {
        if (Dialect::of($this->db)->isSqlite()) {
            $this->markTestSkipped('SQLite has one writer: a handler keeps its write transactions short instead (ADR-18).');
        }

        $this->queue->push('test');
        $seen = null;

        ScriptedHandler::$script = function (array $payload, JobContext $context) use (&$seen): void {
            $this->db->transBegin();
            $context->progress(55);
            $seen = (new JobQueue(DedicatedConnection::open('test-observer'), $this->config))->find($context->job->id)?->progress;
            $this->db->transCommit();
        };

        $this->runNext();

        $this->assertSame(55, $seen);
    }

    public function testTransactionLeftOpenByAFailingHandlerIsRolledBack(): void
    {
        $id = $this->queue->push('test', maxAttempts: 1)->id;

        ScriptedHandler::$script = function (): void {
            $this->db->transBegin();
            $this->queue->push('test', dedupeKey: 'half-done');

            throw new RuntimeException('boom');
        };

        $this->assertSame(JobStatus::Failed, $this->runNext()?->status);
        $this->assertSame(0, $this->db->transDepth);
        $this->assertSame(1, $this->countJobs());
        $this->assertSame(JobStatus::Failed, $this->job($id)->status);
    }

    public function testHandlerThatForgetsToCommitDoesNotCountAsDone(): void
    {
        $id                      = $this->queue->push('test')->id;
        ScriptedHandler::$script = function (): void {
            $this->db->transBegin();
        };

        $this->assertSame(JobStatus::Queued, $this->runNext()?->status);
        $this->assertSame(0, $this->db->transDepth);
        $this->assertStringContainsString('transaction open', (string) $this->job($id)->error);
    }

    public function testStopRequestFinishesTheCurrentJobAndTakesNoMore(): void
    {
        $first                   = $this->queue->push('test')->id;
        $second                  = $this->queue->push('test')->id;
        ScriptedHandler::$script = function (): void {
            $this->stop = true;
        };

        $this->assertSame(1, $this->work());
        $this->assertSame(JobStatus::Done, $this->job($first)->status);
        $this->assertSame(JobStatus::Queued, $this->job($second)->status);
    }

    public function testInterruptibleHandlerHandsTheJobBackOnStop(): void
    {
        $id = $this->queue->push('test')->id;

        ScriptedHandler::$script = function (array $payload, JobContext $context): void {
            $this->stop = true;

            if ($context->isStopRequested()) {
                $context->interrupt();
            }
        };

        $this->work();

        $this->assertSame(JobStatus::Queued, $this->job($id)->status);
        $this->assertSame(0, $this->job($id)->attempts);
    }

    public function testJobTakenOverMidRunIsLeftToTheNewOwner(): void
    {
        $id = $this->queue->push('test')->id;

        ScriptedHandler::$script = function (array $payload, JobContext $context): void {
            $this->age($context->job->id, 301, 'heartbeat_at');
            $this->queue->recoverStale();
            $context->heartbeat();
        };

        $this->assertNull($this->runNext()?->status);
        $this->assertSame(JobStatus::Queued, $this->job($id)->status);
    }

    public function testRunRecoversStaleJobsAndHonoursTheJobLimit(): void
    {
        $abandoned = $this->queue->push('test')->id;
        $this->queue->reserve();
        $this->age($abandoned, 301, 'heartbeat_at');
        $this->queue->push('test');

        $this->assertSame(1, $this->work(maxJobs: 1));
        $this->assertSame(JobStatus::Done, $this->job($abandoned)->status);
        $this->assertSame(1, $this->work());
    }

    private function runNext(): ?JobOutcome
    {
        return $this->worker->runNext(['default'], fn (): bool => $this->stop);
    }

    private function work(int $maxJobs = 0): int
    {
        return $this->worker->run(
            ['default'],
            fn (): bool => $this->stop,
            static function (): void {
            },
            stopWhenEmpty: true,
            maxJobs: $maxJobs,
        );
    }
}
