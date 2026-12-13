<?php

declare(strict_types=1);

namespace Modules\Access\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Access\Services\AccessException;

/**
 * Host-only way back in for an administrator when mail or the CAPTCHA is down.
 */
class RecoveryCommand extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:admin:recovery';
    protected $description = 'Prints a one-time, 15-minute sign-in address for an administrator (no mail, no CAPTCHA).';
    protected $usage       = 'pms:admin:recovery <username>';
    protected $arguments   = ['username' => 'The administrator to sign in'];

    public function run(array $params): int
    {
        $username = (string) ($params[0] ?? CLI::prompt(lang('Identity.cli.username')));

        try {
            $url = service('recovery')->issue($username);
        } catch (AccessException) {
            CLI::error(lang('Access.recovery.notAdmin'));

            return EXIT_ERROR;
        }

        CLI::write(lang('Access.recovery.cli'), 'green');
        CLI::write($url);

        return EXIT_SUCCESS;
    }
}
