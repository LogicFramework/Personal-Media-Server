<?php

declare(strict_types=1);

namespace Modules\Playback\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Modules\Playback\Config\Services;
use Modules\Playback\Config\Streams;

/** The "prune_playback_sessions" job: deletes sessions that ended days ago. */
final class PrunePlaybackSessionsJob implements JobHandler
{
    public const TYPE = 'prune_playback_sessions';

    public function handle(array $payload, JobContext $context): void
    {
        Services::grants()->prune(config(Streams::class)->keepEndedDays * 86_400);
    }
}
