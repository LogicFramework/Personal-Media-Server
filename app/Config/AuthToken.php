<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Config\AuthToken as ShieldAuthToken;

/**
 * Access tokens of apps and televisions (docs/SECURITY.md).
 */
class AuthToken extends ShieldAuthToken
{
    /** A device token ends after this long without use; there is no absolute limit. */
    public int $unusedTokenLifetime = 90 * DAY;

    /**
     * Shield would store a failed token as it was sent, in auth_token_logins.
     * Adding and removing devices is in audit_events instead.
     */
    public int $recordLoginAttempt = Auth::RECORD_LOGIN_ATTEMPT_NONE;
}
