<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\Shield\Entities\User;
use Modules\Admin\Services\UpdateChecker;

/** What the update panel shows, for the administration page and for the About page. */
final class UpdatePanel
{
    /** @return array<string, mixed> */
    public static function data(?User $user = null): array
    {
        $bridge  = service('updateBridge');
        $checker = service('updateChecker');
        $status  = $bridge->status();
        $busy    = $bridge->isPending() || ($status['state'] ?? '') === 'running';

        return [
            'running'       => UpdateChecker::runningRevision(),
            'release'       => UpdateChecker::runningRelease(),
            'last'          => $checker->last(),
            'failure'       => $checker->lastFailure(),
            'enabled'       => $checker->isEnabled(),
            'repo'          => $checker->repo(),
            'ready'         => $bridge->isReady(),
            'pending'       => $bridge->isPending(),
            'status'        => $status,
            'busy'          => $busy,
            // The page asks GitHub as soon as it opens, unless the administrator switched the checks off.
            'autoCheck'     => $checker->isEnabled() && ! $busy,
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
        ];
    }
}
