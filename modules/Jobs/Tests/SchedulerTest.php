<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use CodeIgniter\Test\StreamFilterTrait;
use InvalidArgumentException;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Services\Scheduler;
use Modules\Jobs\Tests\Support\JobsTestCase;

/**
 * @internal
 */
final class SchedulerTest extends JobsTestCase
{
    use StreamFilterTrait;

    private const DAY = 86400;

    public function testEntryIsEnqueuedWhenDue(): void
    {
        $this->config->schedule = ['nightly' => ['type' => 'test', 'everyMinutes' => 60, 'queue' => 'slow', 'payload' => ['a' => 1]]];

        $this->assertSame(['nightly'], $this->scheduler()->enqueueDue());
        $this->assertSame([], $this->scheduler()->enqueueDue(), 'Not twice while queued.');

        $job = $this->queue->reserve(['slow']);
        $this->assertSame(['a' => 1], $job->payload);
        $this->queue->complete($job);
        $this->assertSame([], $this->scheduler()->enqueueDue(), 'Not before the interval has passed.');

        $this->age($job->id, 3600, 'created_at');
        $this->assertSame(['nightly'], $this->scheduler()->enqueueDue());
    }

    public function testLongRunningEntryIsNotDoubled(): void
    {
        $this->config->schedule = ['often' => ['type' => 'test', 'everyMinutes' => 1]];
        $this->scheduler()->enqueueDue();
        $job = $this->queue->reserve();
        $this->age($job->id, 600, 'created_at');

        $this->assertSame([], $this->scheduler()->enqueueDue());
        $this->assertSame(1, $this->countJobs());
    }

    public function testPruningKeepsTheLastRunOfAScheduleEntry(): void
    {
        $this->config->schedule = ['monthly' => ['type' => 'test', 'everyMinutes' => 43200]];

        $this->scheduler()->enqueueDue();
        $first = $this->queue->reserve();
        $this->queue->complete($first);
        $this->age($first->id, 40 * self::DAY, 'created_at', 'updated_at');
        $this->scheduler()->enqueueDue();
        $last = $this->queue->reserve();
        $this->queue->complete($last);
        $this->age($last->id, 10 * self::DAY, 'created_at', 'updated_at');

        $this->assertSame(1, $this->queue->prune());
        $this->assertNull($this->queue->find($first->id));
        $this->assertSame(JobStatus::Done, $this->job($last->id)->status);
        $this->assertSame([], $this->scheduler()->enqueueDue());
    }

    public function testInvalidEntryIsRejected(): void
    {
        $this->config->schedule = ['broken' => ['type' => 'test', 'everyMinutes' => 0]];

        $this->expectException(InvalidArgumentException::class);

        $this->scheduler()->enqueueDue();
    }

    public function testScheduleCommand(): void
    {
        config(Jobs::class)->schedule = ['tick' => ['type' => 'test', 'everyMinutes' => 1]];

        command('jobs:schedule');

        $this->assertStringContainsString('Enqueued: 1.', $this->getStreamFilterBuffer());
        $this->assertSame(1, $this->countJobs());
    }

    protected function tearDown(): void
    {
        config(Jobs::class)->schedule = [];

        parent::tearDown();
    }

    private function scheduler(): Scheduler
    {
        return new Scheduler($this->db, $this->queue, $this->config);
    }
}
