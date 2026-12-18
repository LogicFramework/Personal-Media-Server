<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use Modules\Playback\Jobs\ConvertSubtitleJob;
use Modules\Playback\Jobs\PrunePlaybackSessionsJob;
use Modules\Playback\Jobs\ThumbnailJob;

/**
 * Adds the module's jobs to the queue's configuration.
 */
class Registrar
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function Jobs(): array
    {
        return [
            'handlers' => [
                ConvertSubtitleJob::TYPE       => ConvertSubtitleJob::class,
                PrunePlaybackSessionsJob::TYPE => PrunePlaybackSessionsJob::class,
                ThumbnailJob::TYPE             => ThumbnailJob::class,
            ],
            'schedule' => [
                'prune-playback-sessions' => ['type' => PrunePlaybackSessionsJob::TYPE, 'everyMinutes' => 1440],
                // A few files at a time, behind the library scans like the other housekeeping jobs.
                'make-thumbnails' => ['type' => ThumbnailJob::TYPE, 'everyMinutes' => 5, 'priority' => -10],
            ],
        ];
    }
}
