<?php

declare(strict_types=1);

namespace Modules\Library\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Checks the next few files that were never checked or changed since. Runs FFmpeg, which only the
 * worker may do; reads the files and writes nothing below a media root.
 */
final class FileCheckJob implements JobHandler
{
    public const TYPE = 'file_check';

    public function handle(array $payload, JobContext $context): void
    {
        service('fileChecks')->runBatch(static fn () => $context->heartbeat());
    }
}
