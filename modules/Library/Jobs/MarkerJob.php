<?php

declare(strict_types=1);

namespace Modules\Library\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Takes the audio fingerprints of the next few episodes and looks for intros and credits. Runs
 * FFmpeg, which only the worker may do; reads the files and writes nothing below a media root.
 */
final class MarkerJob implements JobHandler
{
    public const TYPE = 'find_markers';

    public function handle(array $payload, JobContext $context): void
    {
        service('mediaMarkers')->runBatch(static fn () => $context->heartbeat());
    }
}
