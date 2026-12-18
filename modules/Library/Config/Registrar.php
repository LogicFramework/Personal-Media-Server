<?php

declare(strict_types=1);

namespace Modules\Library\Config;

use Modules\Library\Jobs\FileCheckJob;
use Modules\Library\Jobs\MarkerJob;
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
                FileCheckJob::TYPE     => FileCheckJob::class,
                MarkerJob::TYPE        => MarkerJob::class,
            ],
            'schedule' => [
                // Library scan intervals are multiples of this at best.
                'library-scans' => ['type' => ScheduleScansJob::TYPE, 'everyMinutes' => 5],
                // A few files at a time, so that playing is never slowed for long. Below the
                // default priority: a scan asked for (a new library or folder) goes first.
                'file-checks' => ['type' => FileCheckJob::TYPE, 'everyMinutes' => 15, 'priority' => -10],
                'find-markers' => ['type' => MarkerJob::TYPE, 'everyMinutes' => 15, 'priority' => -10],
            ],
        ];
    }
}
