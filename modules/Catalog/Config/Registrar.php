<?php

declare(strict_types=1);

namespace Modules\Catalog\Config;

use Modules\Catalog\Jobs\LinkTitlesJob;
use Modules\Catalog\Jobs\ScheduleLinksJob;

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
                LinkTitlesJob::TYPE    => LinkTitlesJob::class,
                ScheduleLinksJob::TYPE => ScheduleLinksJob::class,
            ],
            'schedule' => [
                'catalog-links' => ['type' => ScheduleLinksJob::TYPE, 'everyMinutes' => 5],
            ],
        ];
    }
}
