<?php

declare(strict_types=1);

namespace Modules\Playback\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Makes the seek-bar pictures of the next few files. Runs FFmpeg, which only the worker may do;
 * reads the files and writes below the cache directory only.
 */
final class ThumbnailJob implements JobHandler
{
    public const TYPE = 'make_thumbnails';

    public function handle(array $payload, JobContext $context): void
    {
        service('mediaThumbnails')->runBatch(static fn () => $context->heartbeat());
    }
}
