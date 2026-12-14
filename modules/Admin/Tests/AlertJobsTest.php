<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * The failed-jobs alert counts a week, not the whole history of the queue.
 *
 * @internal
 */
final class AlertJobsTest extends ActivityTestCase
{
    private function failedJob(int $updatedAt): void
    {
        $this->db->table('jobs')->insert([
            'type'         => 'metadata_fetch',
            'payload'      => '{}',
            'status'       => 'failed',
            'attempts'     => 3,
            'max_attempts' => 3,
            'updated_at'   => gmdate('Y-m-d H:i:s', $updatedAt),
        ]);
    }

    public function testOnlyJobsThatFailedInTheLastWeekRaiseTheAlert(): void
    {
        $now = 1_800_000_000;

        $this->failedJob($now - 8 * 86_400);
        $this->failedJob($now - 7 * 86_400 - 1);
        $this->assertArrayNotHasKey('jobs', service('adminAlerts')->problems($now));

        $this->failedJob($now - 7 * 86_400);
        $this->failedJob($now - 3600);

        $problems = service('adminAlerts')->problems($now);
        $this->assertArrayHasKey('jobs', $problems);
        $this->assertSame(['2'], $problems['jobs']['args']);
    }

    public function testQueuedAndDoneJobsAreNotFailures(): void
    {
        $now = 1_800_000_000;

        foreach (['queued', 'done', 'cancelled'] as $status) {
            $this->db->table('jobs')->insert(['type' => 'x', 'payload' => '{}', 'status' => $status, 'updated_at' => gmdate('Y-m-d H:i:s', $now)]);
        }

        $this->assertArrayNotHasKey('jobs', service('adminAlerts')->problems($now));
    }
}
