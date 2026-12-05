<?php

declare(strict_types=1);

namespace Modules\Library\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Queues a scan of every library whose interval has passed (LIB-09).
 */
final class ScheduleScansJob implements JobHandler
{
    public const TYPE = 'schedule_library_scans';

    public function handle(array $payload, JobContext $context): void
    {
        service('libraries')->enqueueDueScans();
    }
}
