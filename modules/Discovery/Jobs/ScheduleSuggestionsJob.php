<?php

declare(strict_types=1);

namespace Modules\Discovery\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "schedule_suggestions" job, once a day: a build for every profile that did anything lately.
 */
final class ScheduleSuggestionsJob implements JobHandler
{
    public const TYPE = 'schedule_suggestions';

    public function handle(array $payload, JobContext $context): void
    {
        service('suggestionRuns')->scheduleActive();
    }
}
