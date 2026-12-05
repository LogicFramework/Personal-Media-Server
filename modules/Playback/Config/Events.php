<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Entities\User;
use Modules\Playback\Config\Services;

// Signing out, also through a timeout or a ban, ends the account's playback sessions.
Events::on('logout', static function (User $user): void {
    Services::grants()->revokeAccount((int) $user->id);
});
