<?php

declare(strict_types=1);

namespace Modules\Catalog\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "schedule_catalog_links" job: picks up pending files that no announcement
 * led to, for example because a link job was just finishing.
 */
final class ScheduleLinksJob implements JobHandler
{
    public const TYPE = 'schedule_catalog_links';

    public function handle(array $payload, JobContext $context): void
    {
        foreach (service('fileMatching')->librariesWithPending() as $libraryId) {
            LinkRequest::push($libraryId);
        }
    }
}
