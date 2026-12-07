<?php

declare(strict_types=1);

namespace Modules\Sources\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "download_file" job: one download task. The outcome is recorded on the task; a
 * failed download is not retried by the queue, an administrator or the next schedule decides.
 */
final class DownloadFileJob implements JobHandler
{
    public const TYPE = 'download_file';

    public function handle(array $payload, JobContext $context): void
    {
        $id = $payload['task_id'] ?? null;

        if (! is_int($id) || $id < 1) {
            throw new PermanentJobFailure('The job has no task.');
        }

        service('sourceDownloads')->run($id);
    }
}
