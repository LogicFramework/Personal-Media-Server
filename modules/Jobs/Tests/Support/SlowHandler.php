<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests\Support;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Used in a real worker process. Takes `milliseconds`, in small steps; when
 * `interruptible`, it hands the job back as soon as a stop is requested.
 */
final class SlowHandler implements JobHandler
{
    public function handle(array $payload, JobContext $context): void
    {
        $end = microtime(true) + $payload['milliseconds'] / 1000;

        while (microtime(true) < $end) {
            if (($payload['interruptible'] ?? false) && $context->isStopRequested()) {
                $context->interrupt();
            }

            $context->heartbeat();
            usleep(20_000);
        }
    }
}
