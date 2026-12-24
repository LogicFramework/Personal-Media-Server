<?php

declare(strict_types=1);

namespace Modules\Access\Controllers\Admin;

use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use DateTimeZone;
use App\Controllers\AdminController;

/**
 * What the invitation, member and mail pages share: the administration shell, the password
 * confirmation of AdminController and the display of times. The routes require an administrator.
 */
abstract class AccessAdminController extends AdminController
{
    /**
     * @param string               $name    view below Views/admin/
     * @param string               $section entry of the administration navigation
     * @param array<string, mixed> $data
     */
    protected function render(string $name, string $section, string $title, array $data = []): string
    {
        return $this->adminPage('Modules\Access\Views\admin\\' . $name, $section, $title, $data + [
            // Safe HTML: the views print it as it is.
            'when' => static fn (?int $time): string => $time === null ? '' : local_time($time),
        ]);
    }

    /** A date typed in a date field as the end of that day in the server's time zone. */
    protected function dateToTime(string $date): ?int
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return (new DateTimeImmutable($date . ' 23:59:59', $this->zone()))->getTimestamp();
    }

    protected function timeToDate(?int $time): string
    {
        return $time === null ? '' : (new DateTimeImmutable('@' . $time))->setTimezone($this->zone())->format('Y-m-d');
    }

    private function zone(): DateTimeZone
    {
        return new DateTimeZone((string) config('App')->appTimezone ?: 'UTC');
    }

    /** @throws PageNotFoundException */
    protected function notFound(): never
    {
        throw PageNotFoundException::forPageNotFound();
    }

    /** @return array<string, mixed>|null the flashed input of a refused form */
    protected function typed(string $key): ?array
    {
        $typed = session($key);

        return is_array($typed) ? $typed : null;
    }
}
