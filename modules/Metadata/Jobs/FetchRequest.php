<?php

declare(strict_types=1);

namespace Modules\Metadata\Jobs;

/**
 * Queues the metadata job, once while one is queued or running.
 */
final class FetchRequest
{
    /**
     * @return bool false when one was already queued or running
     */
    public static function push(): bool
    {
        return service('jobQueue')->push(FetchMetadataJob::TYPE, dedupeKey: FetchMetadataJob::TYPE)->created;
    }
}
