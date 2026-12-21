<?php

declare(strict_types=1);

namespace Modules\Admin\Jobs;

use Modules\Jobs\Services\JobContext;
use Modules\Jobs\Services\JobHandler;
use Throwable;

/**
 * Sends one message to one notification target (ADM-09). A failure is tried again with the queue's
 * usual delays; the target keeps the last outcome for the page. A removed target sends nothing.
 */
final class DeliverNotificationJob implements JobHandler
{
    public const TYPE = 'deliver_notification';

    public function handle(array $payload, JobContext $context): void
    {
        $targets = service('notificationTargets');
        $target  = $targets->find((int) ($payload['target_id'] ?? 0));
        $message = $payload['message'] ?? null;

        if ($target === null || ! is_array($message)) {
            return;
        }

        try {
            service('notificationSender')->send($target, $message);
        } catch (Throwable $e) {
            $targets->recordOutcome($target['id'], $e->getMessage());

            throw $e;
        }

        $targets->recordOutcome($target['id'], null);
    }
}
