<?php

declare(strict_types=1);

namespace Modules\Access\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Host-only way back in for an administrator who lost the phone with the authenticator app and
 * every recovery code (ACC-03). Audited as two_factor.disabled by "cli".
 */
class TwoFactorDisableCommand extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:2fa:disable';
    protected $description = 'Turns two-factor sign-in off for an account (lost phone and recovery codes).';
    protected $usage       = 'pms:2fa:disable <username or email>';
    protected $arguments   = ['account' => 'The username or email address of the account'];

    public function run(array $params): int
    {
        $name = mb_strtolower(trim((string) ($params[0] ?? CLI::prompt(lang('Identity.cli.username')))));
        $user = $name === '' ? null : auth()->getProvider()->findByCredentials(['username' => $name]);

        if ($user === null && str_contains($name, '@')) {
            $row  = service('members')->byEmail($name);
            $user = $row === null ? null : auth()->getProvider()->findById((int) $row['user_id']);
        }

        if ($user === null) {
            CLI::error(lang('Access.twoFactor.cliNotFound'));

            return EXIT_ERROR;
        }

        $wasOn = service('twoFactor')->disable((int) $user->id, null, 'cli', null);

        CLI::write(lang($wasOn ? 'Access.twoFactor.cliDisabled' : 'Access.twoFactor.cliWasOff', [(string) $user->username]), $wasOn ? 'green' : 'yellow');

        return EXIT_SUCCESS;
    }
}
