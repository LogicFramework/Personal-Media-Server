<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use Modules\Identity\Services\AccountService;
use Modules\Playback\Config\Services;

// Identity knows nothing of playback: a new password also ends the account's
// playback grants, as a reset by an administrator does.
Events::on(AccountService::PASSWORD_CHANGED, static function (int $userId): void {
    Services::grants()->revokeAccount($userId, 'password_changed');
});
