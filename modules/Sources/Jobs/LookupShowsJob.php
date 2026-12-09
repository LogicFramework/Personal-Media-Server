<?php

declare(strict_types=1);

namespace Modules\Sources\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "lookup_shows" job: the followed shows without a TMDB match yet get one (picture,
 * summary, year). A show TMDB does not know is recorded as looked up and left alone.
 */
final class LookupShowsJob implements JobHandler
{
    public const TYPE = 'lookup_shows';

    public function handle(array $payload, JobContext $context): void
    {
        $lookup = service('sourceShowLookup');

        foreach ($lookup->pending() as $seriesId) {
            $lookup->lookup($seriesId);
        }
    }
}
