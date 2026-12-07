<?php

declare(strict_types=1);

namespace Modules\Sources\Config;

use Modules\Sources\Jobs\ScanSourceJob;
use Modules\Sources\Jobs\ScheduleSourcesJob;

/**
 * Adds the module's jobs to the queue's configuration, and nothing at all while the
 * module is switched off.
 */
class Registrar
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function Jobs(): array
    {
        if (! config(Sources::class)->enabled) {
            return [];
        }

        return [
            'handlers' => [
                ScanSourceJob::TYPE      => ScanSourceJob::class,
                ScheduleSourcesJob::TYPE => ScheduleSourcesJob::class,
            ],
            'schedule' => [
                'sources' => ['type' => ScheduleSourcesJob::TYPE, 'everyMinutes' => 5],
            ],
        ];
    }
}
