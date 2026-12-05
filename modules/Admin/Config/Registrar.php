<?php

declare(strict_types=1);

namespace Modules\Admin\Config;

use Modules\Admin\Jobs\HealthCheckJob;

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
            'handlers' => [HealthCheckJob::TYPE => HealthCheckJob::class],
            'schedule' => [
                'health-check' => ['type' => HealthCheckJob::TYPE, 'everyMinutes' => 60],
            ],
        ];
    }
}
