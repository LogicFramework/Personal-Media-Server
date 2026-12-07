<?php

declare(strict_types=1);

namespace Modules\Sources\Jobs;

use Config\Database;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Sources\Downloads\DownloadRepository;

/**
 * The "schedule_downloads" job: creates tasks for the followed episodes that are missing
 * from authorized sources and queues what is ready. Registered only when downloads are on.
 */
final class ScheduleDownloadsJob implements JobHandler
{
    public const TYPE = 'schedule_downloads';

    public function handle(array $payload, JobContext $context): void
    {
        $tasks = new DownloadRepository(Database::connect());
        $tasks->queueWanted();

        foreach ($tasks->queued() as $id) {
            service('jobQueue')->push(DownloadFileJob::TYPE, ['task_id' => $id], ScanSourceJob::QUEUE, 0, 1, 0, DownloadFileJob::TYPE . ':' . $id);
        }
    }
}
