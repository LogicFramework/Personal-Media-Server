<?php

declare(strict_types=1);

namespace Modules\Catalog\Jobs;

use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "catalog_link" job: links the pending files of one library. Payload: library_id.
 */
final class LinkTitlesJob implements JobHandler
{
    public const TYPE = 'catalog_link';

    public function handle(array $payload, JobContext $context): void
    {
        $libraryId = $payload['library_id'] ?? null;

        if (! is_int($libraryId)) {
            throw new PermanentJobFailure('Invalid catalog job payload.');
        }

        service('catalogLinker')->linkLibrary($libraryId, static function () use ($context): void {
            $context->heartbeat();

            // Linked files are off the pending list, so the next run goes on from here.
            if ($context->isStopRequested()) {
                $context->interrupt();
            }
        });
    }
}
