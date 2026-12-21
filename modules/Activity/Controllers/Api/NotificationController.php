<?php

declare(strict_types=1);

namespace Modules\Activity\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Activity\Config\Services;
use Modules\Activity\Services\Notifications;
use Modules\Identity\Controllers\Api\ApiController;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;

/**
 * The header bell (docs/API.md, Notifications): what the account may hear of, and what it read.
 */
final class NotificationController extends ApiController
{
    /** Ids one request may mark. */
    private const MAX_IDS = 500;

    public function index(): ResponseInterface
    {
        $notifications = Services::notifications();
        $actor         = $this->actor();

        return $this->response->setJSON([
            'data' => $notifications->feed($actor),
            'meta' => ['unread' => $notifications->unread($actor), 'window_days' => Notifications::WINDOW_DAYS],
        ]);
    }

    /** `{ "ids": [...] }` marks those, `{ "all": true }` everything there is now. */
    public function read(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $body = $this->body();

            if (($body['all'] ?? null) === true && ! array_key_exists('ids', $body)) {
                Services::notifications()->markAllRead($this->actor());

                return $this->noContent();
            }

            $ids = $body['ids'] ?? null;

            $valid = is_array($ids) && array_is_list($ids) && $ids !== [] && count($ids) <= self::MAX_IDS
                && array_filter($ids, static fn (mixed $id): bool => ! is_int($id) || $id < 1) === [];

            if (! $valid) {
                throw IdentityException::invalid(['ids' => lang('Activity.error.notificationIds')]);
            }

            Services::notifications()->markRead($this->actor(), $ids);

            return $this->noContent();
        });
    }

    private function actor(): Actor
    {
        $account = $this->account();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }
}
