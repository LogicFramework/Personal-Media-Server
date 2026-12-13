<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/** The hourly look at what needs an administrator, and the email about it. */
final class AlertJob implements JobHandler
{
    public const TYPE = 'admin_alerts';

    public function handle(array $payload, JobContext $context): void
    {
        $context->heartbeat();
        service('adminAlerts')->run(time());
    }
}
