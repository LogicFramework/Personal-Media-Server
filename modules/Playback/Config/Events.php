<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Entities\User;
use Modules\Playback\Config\Services;
use Modules\Playback\Services\WebSession;

// Signing out, also through a timeout, ends the playback sessions started from
// this browser. Other devices keep playing; what concerns the whole account
// (password, ban, deletion, ending all sessions) is checked by PlaybackAccess.
Events::on('logout', static function (User $user): void {
    $webSession = WebSession::of(service('request'));

    if ($webSession !== null) {
        Services::grants()->revokeWebSession((int) $user->id, $webSession);
    }
});
