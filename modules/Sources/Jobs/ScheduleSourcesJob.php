<?php

declare(strict_types=1);

namespace Modules\Sources\Jobs;

use Config\Database;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Sources\Repositories\SourceStateRepository;

/**
 * The "schedule_sources" job: queues a scan for every source that is due, on the
 * module's own queue so slow sources never delay library scans. A source already
 * queued or running is not queued twice.
 */
final class ScheduleSourcesJob implements JobHandler
{
    public const TYPE = 'schedule_sources';

    public function handle(array $payload, JobContext $context): void
    {
        foreach ((new SourceStateRepository(Database::connect()))->due() as $id) {
            service('jobQueue')->push(ScanSourceJob::TYPE, ['source_id' => $id], ScanSourceJob::QUEUE, 0, 1, 0, ScanSourceJob::TYPE . ':' . $id);
        }
    }
}
