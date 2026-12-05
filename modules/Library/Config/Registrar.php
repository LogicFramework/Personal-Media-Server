<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Jobs\ScheduleScansJob;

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
                ScanLibraryJob::TYPE   => ScanLibraryJob::class,
                ScheduleScansJob::TYPE => ScheduleScansJob::class,
            ],
            'schedule' => [
                // Library scan intervals are multiples of this at best.
                'library-scans' => ['type' => ScheduleScansJob::TYPE, 'everyMinutes' => 5],
            ],
        ];
    }
}
