<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;

/**
 * Queues messages about new titles and versions for the notification targets (ADM-09). Queued
 * after new notifications, and by the scheduler as a net under a missed event; repeats are harmless.
 */
final class AnnounceJob implements JobHandler
{
    public const TYPE = 'announce_notifications';

    public function handle(array $payload, JobContext $context): void
    {
        $context->heartbeat();
        service('announcements')->run();
    }
}
