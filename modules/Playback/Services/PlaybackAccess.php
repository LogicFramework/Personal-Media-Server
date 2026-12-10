<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\Profile;
use Modules\Identity\Services\ProfileService;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;
use Modules\Library\Services\PlayableFiles;

/**
 * The check behind every request that uses a session (STREAMING §4): the
 * account, its password, the profile, its PIN and the right to play the file.
 * Streaming requests carry no cookie, so nothing is taken from a sign-in session.
 */
class PlaybackAccess
{
    public function __construct(
        private readonly PlayableFiles $files,
        private readonly ProfileService $profiles,
    ) {
    }

    public static function actor(User $account): Actor
    {
        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }

    /**
     * Changes when the password or the profile's PIN changes, or when all
     * sessions of the account are ended, which ends the sessions made before.
     */
    public function mark(User $account, Profile $profile): string
    {
        // Identity's mark of "every sign-in before this moment is over". A signed-out
        // device may never send another request, so its streams are refused here.
        $ended = (int) service('settings')->get(Identity::class . '.sessionsRevokedAt', 'user:' . $account->id);

        return hash('sha256', $account->getPasswordHash() . "\n" . $profile->pinHash . ($ended === 0 ? '' : "\n" . $ended));
    }

    /**
     * @param object $session a playback_sessions row that has an owner
     */
    public function check(object $session): AccessState
    {
        $account = auth()->getProvider()->findById((int) $session->user_id);

        if ($account === null || $account->isBanned()) {
            return AccessState::Lost;
        }

        try {
            $profile = $this->profiles->get($account, (int) $session->profile_id);
            $file    = $this->files->find(self::actor($account), (int) $session->media_file_id);
        } catch (IdentityException | LibraryException) {
            return AccessState::Lost;
        }

        if (! hash_equals($session->auth_mark, $this->mark($account, $profile))) {
            return AccessState::Lost;
        }

        // A moved file keeps its id, while the session still names the old path,
        // where something else may be by now.
        return $file->status !== 'missing'
            && $file->rootKey === $session->media_root_key
            && $file->relativePath === $session->relative_path
                ? AccessState::Allowed
                : AccessState::Unavailable;
    }
}
