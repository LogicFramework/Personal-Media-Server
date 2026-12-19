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

        return [
            'running'       => UpdateChecker::runningRevision(),
            'release'       => UpdateChecker::runningRelease(),
            'last'          => $checker->last(),
            'failure'       => $checker->lastFailure(),
            'enabled'       => $checker->isEnabled(),
            'repo'          => $checker->repo(),
            'ready'         => $bridge->isReady(),
            'pending'       => $bridge->isPending(),
            'status'        => $bridge->status(),
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
        ];
    }
}
