<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Activity\Services\Notifications;
use Modules\Activity\Services\TitleRequests;
use Modules\Admin\Config\Services as AdminServices;
use Modules\Identity\Services\AccountService;
use Modules\Playback\Config\Services;

// Identity knows nothing of playback: a new password also ends the account's
// playback grants, as a reset by an administrator does.
Events::on(AccountService::PASSWORD_CHANGED, static function (int $userId): void {
    Services::grants()->revokeAccount($userId, 'password_changed');
});

// News for the notification targets (ADM-09). Both only queue jobs: nothing is sent while a page
// is being answered, and a target that fails holds up nothing.
Events::on(Notifications::RECORDED, static function (): void {
    AdminServices::announcements()->queueRun();
});

Events::on(TitleRequests::ADDED, static function (string $text): void {
    AdminServices::announcements()->requestAdded($text);
});
