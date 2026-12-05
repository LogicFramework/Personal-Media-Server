<?php

declare(strict_types=1);

namespace Modules\Metadata\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Metadata\Config\Metadata;

/**
 * The "schedule_metadata" job: tidies the local pictures, and queues a lookup
 * when something waits that no announcement led to.
 */
final class ScheduleMetadataJob implements JobHandler
{
    public const TYPE = 'schedule_metadata';

    public function handle(array $payload, JobContext $context): void
    {
        $artwork = service('artworkSync');
        $artwork?->maintain();
        service('metadataRepository')->removeUnused();

        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->tmdbToken !== '' && (service('catalogMetadata')->hasPending() || ($artwork?->hasWaiting() ?? false))) {
            FetchRequest::push();
        }
    }
}
