<?php

declare(strict_types=1);

namespace Modules\Sources\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Sources\Scanning\ScanOutcome;

/**
 * The "scan_source" job: one scan of one source. A failed scan is a recorded outcome,
 * not a failed job: the scanner schedules the next one itself.
 */
final class ScanSourceJob implements JobHandler
{
    public const TYPE  = 'scan_source';
    public const QUEUE = 'sources';

    public function handle(array $payload, JobContext $context): void
    {
        $id = $payload['source_id'] ?? null;

        if (! is_int($id) || $id < 1) {
            throw new PermanentJobFailure('The job has no source.');
        }

        $outcome = service('sourceScanner')->scan($id);

        // New items may belong to shows somebody follows; this only adds expected episodes.
        if ($outcome->status !== ScanOutcome::SKIPPED) {
            service('sourceTracking')->refreshAll();
        }
    }
}
