<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;

/**
 * The notifications of the header bell: a page that works without JavaScript, and the same list
 * as a fragment for the menu under the bell. Who hears of what is decided by Activity.
 */
class NotificationController extends BrowseController
{
    public function index(): string
    {
        return view('Modules\Browse\Views\notifications', [
            'title' => lang('Browse.notifications.title'),
        ] + $this->list());
    }

    /** The list alone, for the menu under the bell. */
    public function panel(): ResponseInterface
    {
        return $this->response
            ->setHeader('Cache-Control', 'no-store')
            ->setBody(view('Modules\Browse\Views\notification-list', $this->list() + ['compact' => true], ['saveData' => false]));
    }

    /** `ids[]` marks those, `all` everything there is now. */
    public function read(): RedirectResponse
    {
        $notifications = service('notifications');
        $ids           = $this->request->getPost('ids');

        if ($this->request->getPost('all') === '1') {
            $notifications->markAllRead($this->actor());
        } elseif (is_array($ids)) {
            $notifications->markRead($this->actor(), array_slice(array_values(array_map(intval(...), array_filter($ids, is_string(...)))), 0, 500));
        }

        return redirect()->to('/notifications');
    }

    /** @return array{entries: list<array<string, mixed>>, unread: int} */
    private function list(): array
    {
        $notifications = service('notifications');
        $entries       = [];

        foreach ($notifications->feed($this->actor()) as $entry) {
            $entries[] = $entry + ['at' => Time::parse($entry['created_at'])->setTimezone(app_timezone())];
        }

        return ['entries' => $entries, 'unread' => $notifications->unread($this->actor())];
    }
}
