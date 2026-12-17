<?php

declare(strict_types=1);

namespace Modules\Metadata\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Metadata\Config\Metadata;

/**
 * The "schedule_metadata" job: deletes what has grown too old (MET-04), tidies
 * the local pictures, and queues a lookup when something waits that no
 * announcement led to.
 */
final class ScheduleMetadataJob implements JobHandler
{
    public const TYPE = 'schedule_metadata';

    public function handle(array $payload, JobContext $context): void
    {
        $retention = service('metadataRetention');
        // First, and also without a token: the terms do not wait.
        $retention->purge();

        $artwork = service('artworkSync');
        $artwork?->maintain();

        /** @var Metadata $config */
        $config = config(Metadata::class);

        if ($config->token() === '') {
            return;
        }

        $retention->requeue();

        if ($retention->hasWork() || ($artwork?->hasWaiting() ?? false) || service('expectedEpisodes')->hasDue()) {
            FetchRequest::push();
        }
    }
}
