<?php

declare(strict_types=1);

namespace Modules\Catalog\Jobs;

/**
 * Queues the linking of a library, once while one is queued or running.
 */
final class LinkRequest
{
    public static function push(int $libraryId): void
    {
        service('jobQueue')->push(
            LinkTitlesJob::TYPE,
            ['library_id' => $libraryId],
            dedupeKey: LinkTitlesJob::TYPE . ':' . $libraryId,
        );
    }
}
