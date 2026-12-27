<?php

declare(strict_types=1);

namespace Modules\Metadata\Config;

use Modules\Metadata\Jobs\FetchCandidateJob;
use Modules\Metadata\Jobs\FetchMetadataJob;
use Modules\Metadata\Jobs\FetchPersonJob;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Jobs\TmdbChangesJob;
use Modules\Metadata\Services\Artwork\FrameStills;
use Modules\Metadata\Services\Artwork\TitleArtwork;

/**
 * Adds the module's jobs to the queue and its pictures to the catalog.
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
                FetchMetadataJob::TYPE    => FetchMetadataJob::class,
                ScheduleMetadataJob::TYPE => ScheduleMetadataJob::class,
                FetchPersonJob::TYPE      => FetchPersonJob::class,
                FetchCandidateJob::TYPE   => FetchCandidateJob::class,
                TmdbChangesJob::TYPE      => TmdbChangesJob::class,
            ],
            'schedule' => [
                'metadata' => ['type' => ScheduleMetadataJob::TYPE, 'everyMinutes' => 15],
                // Which records changed at TMDB since yesterday; a housekeeping job like the file checks.
                'tmdb-changes' => ['type' => TmdbChangesJob::TYPE, 'everyMinutes' => 1440, 'priority' => -10],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function Catalog(): array
    {
        return ['artwork' => TitleArtwork::class, 'episodeStills' => FrameStills::class];
    }
}
