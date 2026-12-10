<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Config\Auth as ShieldAuth;

/**
 * Shield settings (docs/SECURITY.md): username and password only, no
 * self-registration, no magic links, no remember-me.
 */
class Auth extends ShieldAuth
{
    public array $authenticators = [
        'session' => Session::class,
        'tokens'  => AccessTokens::class,
    ];

    public array $authenticationChain = ['session'];
    public bool $allowRegistration    = false;
    public bool $allowMagicLinkLogins = false;

    /**
     * Remember-me would outlive the absolute session timeout.
     */
    public array $sessionConfig = [
        'field'              => 'user',
        'allowRemembering'   => false,
        'rememberCookieName' => 'remember',
        'rememberLength'     => 30 * DAY,
    ];

    /**
     * Stored lowercase so that names are unique regardless of case.
     */
    public array $usernameValidationRules = [
        'label' => 'Auth.username',
        'rules' => [
            'required',
            'max_length[30]',
            'min_length[3]',
            'regex_match[/\A[a-z0-9\.]+\z/]',
        ],
    ];

    public array $validFields         = ['username'];
    public int $minimumPasswordLength = 10;
    public string $hashAlgorithm      = PASSWORD_ARGON2ID;

    /**
     * Verified when the username is unknown so that both cases take as long.
     * Must use the same algorithm and costs as real hashes.
     */
    public string $dummyPasswordHash = '$argon2id$v=19$m=65536,t=4,p=1$RDR5LklCSWROaXVDcEdLaw$KtNY/t8Ng9D7X7FpOljIiJMxG3dJLNteRVOcYPGoOfM';
}
