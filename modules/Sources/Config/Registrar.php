<?php

declare(strict_types=1);

namespace Modules\Sources\Config;

use Modules\Sources\Jobs\DownloadFileJob;
use Modules\Sources\Jobs\LookupShowsJob;
use Modules\Sources\Jobs\ScanSourceJob;
use Modules\Sources\Jobs\ScheduleDownloadsJob;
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

        $jobs = [
            'handlers' => [
                ScanSourceJob::TYPE      => ScanSourceJob::class,
                ScheduleSourcesJob::TYPE => ScheduleSourcesJob::class,
                LookupShowsJob::TYPE     => LookupShowsJob::class,
            ],
            'schedule' => [
                'sources'      => ['type' => ScheduleSourcesJob::TYPE, 'everyMinutes' => 5],
                'source-shows' => ['type' => LookupShowsJob::TYPE, 'everyMinutes' => 30, 'queue' => ScanSourceJob::QUEUE],
            ],
        ];

        // Downloads exist only when the operator also turned them on.
        if (config(Sources::class)->downloadsEnabled) {
            $jobs['handlers'][ScheduleDownloadsJob::TYPE] = ScheduleDownloadsJob::class;
            $jobs['handlers'][DownloadFileJob::TYPE]      = DownloadFileJob::class;
            $jobs['schedule']['source-downloads']         = ['type' => ScheduleDownloadsJob::TYPE, 'everyMinutes' => 10, 'queue' => ScanSourceJob::QUEUE];
        }

        return $jobs;
    }
}
