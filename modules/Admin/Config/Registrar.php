<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

use Modules\Admin\Jobs\AlertJob;
use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Admin\Jobs\PlaybackCheckJob;
use Modules\Admin\Jobs\UpdateCheckJob;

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
            'handlers' => [HealthCheckJob::TYPE => HealthCheckJob::class, UpdateCheckJob::TYPE => UpdateCheckJob::class, AlertJob::TYPE => AlertJob::class, PlaybackCheckJob::TYPE => PlaybackCheckJob::class],
            'schedule' => [
                'health-check' => ['type' => HealthCheckJob::TYPE, 'everyMinutes' => 60],
                'admin-alerts' => ['type' => AlertJob::TYPE, 'everyMinutes' => 60],
                'update-check' => ['type' => UpdateCheckJob::TYPE, 'everyMinutes' => 1440],
            ],
        ];
    }
}
