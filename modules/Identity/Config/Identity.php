<?php

declare(strict_types=1);

namespace Modules\Identity\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Account, session and PIN limits (docs/SECURITY.md). Durations in seconds.
 */
class Identity extends BaseConfig
{
    /** Safety net only: six calendar months of silence (Config\Session::$expiration is in line). A browser sign-in really ends six calendar months after it began, kept by WebSessions. */
    public int $sessionIdleSeconds = 16_070_400;

    /** Signed out this long after sign-in, however active. */
    public int $sessionAbsoluteSeconds = 2_592_000;

    /**
     * Sessions of an account started at or before this moment are over. Set per
     * account (setting context "user:<id>") when an administrator ends them.
     */
    public int $sessionsRevokedAt = 0;

    /** A protected profile asks for its PIN again after this much inactivity. */
    public int $profileIdleSeconds = 1800;

    /** Password attempts allowed per window for one username from one address. */
    public int $attemptsPerUsername = 5;

    /** For one username from all addresses together. */
    public int $attemptsPerUsernameGlobal = 50;

    /** From one address, whatever the username. */
    public int $attemptsPerAddress = 20;
    public int $attemptWindowSeconds = 300;

    /** Pairing codes one address may ask for. */
    public int $pairingStartsPerAddress = 10;

    public int $pairingStartWindowSeconds = 600;

    /** Polls of waiting televisions from one address. */
    public int $pairingPollsPerAddress = 120;

    public int $pairingPollWindowSeconds = 60;

    /** Wrong pairing codes one account may type per attemptWindowSeconds. */
    public int $wrongUserCodesPerAccount = 10;

    /** Wrong PINs before a profile is locked. */
    public int $pinMaxAttempts = 5;

    /** First lockout; it doubles on each repetition up to the maximum. */
    public int $pinLockSeconds = 300;

    public int $pinMaxLockSeconds = 86_400;

    /**
     * Roles whose accounts may turn on two-factor sign-in (ACC-03). Members sign in with email
     * codes only in this version; adding 'member' here is all the code needs to offer it to them.
     *
     * @var list<string>
     */
    public array $twoFactorRoles = ['admin'];

    /** Codes (authenticator or recovery) one address may try per attemptWindowSeconds. */
    public int $twoFactorAttemptsPerAddress = 20;

    /** Codes one account may be tried with per attemptWindowSeconds, from all addresses. */
    public int $twoFactorAttemptsPerAccount = 10;

    /**
     * Whether settings, invitations, access changes and deletions ask for the account password
     * again. Off: being signed in is enough. Set `identity.askPasswordAgain = true` in `.env` to
     * turn it back on (docs/SECURITY.md).
     */
    public bool $askPasswordAgain = false;

    /** How long a re-entered account password counts as recent, when it is asked again. */
    public int $passwordConfirmationSeconds = 900;

    /** How long a device remembers a profile that has no PIN. */
    public int $rememberProfileSeconds = 31_536_000;

    /** Built-in avatars: public/assets/avatars/<key>.svg. */
    public array $avatars = ['fox', 'owl', 'cat', 'bear', 'frog', 'panda', 'rocket', 'star'];

    /**
     * Languages a profile can prefer for audio and subtitles: ISO 639-1 codes, plus "pt-BR".
     * The names shown come from the interface language through intl.
     *
     * @var list<string>
     */
    public array $subtitleLanguages = [
        'ar', 'bg', 'bn', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fa', 'fi', 'fr', 'he', 'hi', 'hr', 'hu',
        'id', 'it', 'ja', 'ko', 'lt', 'lv', 'nl', 'no', 'pl', 'pt', 'pt-BR', 'ro', 'ru', 'sk', 'sl', 'sq', 'sr',
        'sv', 'th', 'tr', 'uk', 'vi', 'zh',
    ];
}
