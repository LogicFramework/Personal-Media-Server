<?php

declare(strict_types=1);

namespace Modules\Discovery\Jobs;

use Modules\Discovery\Config\Discovery;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * The "build_suggestions" job: one profile's suggestions. When it queued TMDB lookups it runs
 * again a little later, with what they brought.
 */
final class BuildSuggestionsJob implements JobHandler
{
    public const TYPE = 'build_suggestions';

    public function handle(array $payload, JobContext $context): void
    {
        $profileId = $payload['profile_id'] ?? null;

        if (! is_int($profileId)) {
            return;
        }

        if (service('suggestionRuns')->run($profileId)) {
            $context->postpone(config(Discovery::class)->continueDelaySeconds);
        }
    }
}
