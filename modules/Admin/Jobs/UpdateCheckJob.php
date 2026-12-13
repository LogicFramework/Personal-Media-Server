<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/** The daily look at GitHub for a newer revision, unless the administrator switched it off. */
final class UpdateCheckJob implements JobHandler
{
    public const TYPE = 'update_check';

    public function handle(array $payload, JobContext $context): void
    {
        $checker = service('updateChecker');

        if ($checker->isEnabled()) {
            $context->heartbeat();
            $checker->check();
        }
    }
}
