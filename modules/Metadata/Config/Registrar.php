<?php

declare(strict_types=1);

namespace Modules\Metadata\Config;

use Modules\Metadata\Jobs\FetchMetadataJob;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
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
            ],
            'schedule' => [
                'metadata' => ['type' => ScheduleMetadataJob::TYPE, 'everyMinutes' => 15],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function Catalog(): array
    {
        return ['artwork' => TitleArtwork::class];
    }
}
