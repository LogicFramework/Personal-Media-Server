<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Admin\Config\Services;
use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Runs the health check in the worker and records the result for the web
 * interface. It runs external programs, which PHP-FPM must not do.
 */
final class HealthCheckJob implements JobHandler
{
    public const TYPE = 'health_check';

    public function handle(array $payload, JobContext $context): void
    {
        $context->heartbeat();
        $results = service('doctor')->examine();
        $context->heartbeat();
        Services::healthReports()->record($results);
    }
}
