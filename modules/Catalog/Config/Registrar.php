<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use Modules\Catalog\Jobs\LinkTitlesJob;
use Modules\Catalog\Jobs\ScheduleLinksJob;
use Modules\Catalog\Services\RatedFiles;

/**
 * Adds the module's jobs to the queue's configuration, and tells Library what files show.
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
                LinkTitlesJob::TYPE    => LinkTitlesJob::class,
                ScheduleLinksJob::TYPE => ScheduleLinksJob::class,
            ],
            'schedule' => [
                'catalog-links' => ['type' => ScheduleLinksJob::TYPE, 'everyMinutes' => 5],
            ],
        ];
    }

    /**
     * Which files an age limit leaves playable (PRO-05).
     *
     * @return array<string, string>
     */
    public static function Library(): array
    {
        return ['fileGate' => RatedFiles::class];
    }
}
