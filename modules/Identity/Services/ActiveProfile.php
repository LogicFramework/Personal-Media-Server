<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Shield\Entities\User;

/**
 * The identity of the signed-in account. There is nothing to select: one account, one identity
 * (contract revision 2). Kept as a service so the catalogue, activity and playback code ask the
 * same question they always did.
 */
class ActiveProfile
{
    public function __construct(private readonly ProfileService $profiles)
    {
    }

    public function current(User $account): Profile
    {
        return $this->profiles->identity($account);
    }

    /** The interface language of the signed-in account, or null when nobody is signed in. */
    public function sessionLocale(): ?string
    {
        $account = service('signIn')->peekUser();

        return $account === null ? null : $this->profiles->identity($account)->locale;
    }
}
