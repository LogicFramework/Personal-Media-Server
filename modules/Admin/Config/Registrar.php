<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

use Modules\Admin\Jobs\AlertJob;
use Modules\Admin\Jobs\AnnounceJob;
use Modules\Admin\Jobs\DeliverNotificationJob;
use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Admin\Jobs\PlaybackCheckJob;
use Modules\Admin\Jobs\UpdateCheckJob;
use Modules\Admin\Jobs\WatchImportJob;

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
            'handlers' => [HealthCheckJob::TYPE => HealthCheckJob::class, UpdateCheckJob::TYPE => UpdateCheckJob::class, AlertJob::TYPE => AlertJob::class, PlaybackCheckJob::TYPE => PlaybackCheckJob::class, AnnounceJob::TYPE => AnnounceJob::class, DeliverNotificationJob::TYPE => DeliverNotificationJob::class, WatchImportJob::TYPE => WatchImportJob::class],
            'schedule' => [
                'health-check' => ['type' => HealthCheckJob::TYPE, 'everyMinutes' => 60],
                'admin-alerts' => ['type' => AlertJob::TYPE, 'everyMinutes' => 60],
                'update-check' => ['type' => UpdateCheckJob::TYPE, 'everyMinutes' => 1440],
                // A net under a missed event; it sends nothing without notification targets.
                'announce' => ['type' => AnnounceJob::TYPE, 'everyMinutes' => 15],
                // Forgets the keys of imports left waiting (ADM-10).
                'watch-import-expire' => ['type' => WatchImportJob::TYPE, 'everyMinutes' => 60, 'payload' => ['step' => WatchImportJob::EXPIRE]],
            ],
        ];
    }
}
