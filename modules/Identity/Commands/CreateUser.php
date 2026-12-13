<?php

declare(strict_types=1);

namespace Modules\Identity\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;

/**
 * Creates an account (ACC-02). The password is never a command argument, so it
 * does not appear in the shell history or the process list.
 */
class CreateUser extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:user:create';
    protected $description = 'Creates an administrator account; members join by invitation.';
    protected $usage       = 'pms:user:create <username> --admin [--email=<address>] [--password-stdin]';
    protected $arguments   = ['username' => '3 to 30 letters, digits or dots'];
    protected $options     = [
        '--admin'          => 'Required: only administrators are created here',
        '--email'          => 'Email address of the administrator (to sign in with a code)',
        '--password-stdin' => 'Read the password from the first line of standard input',
    ];

    /** Replaced by tests. */
    public static string $inputStream = 'php://stdin';

    public function run(array $params): int
    {
        $username = (string) ($params[0] ?? CLI::prompt(lang('Identity.cli.username')));
        $admin    = array_key_exists('admin', $params) || CLI::getOption('admin') !== null;

        if (! $admin) {
            CLI::error(lang('Identity.cli.invitationOnly'));

            return EXIT_ERROR;
        }

        $email = CLI::getOption('email');
        $piped    = array_key_exists('password-stdin', $params) || CLI::getOption('password-stdin') !== null;

        if ($piped) {
            $password = rtrim((string) fgets(fopen(self::$inputStream, 'rb')), "\r\n");
        } else {
            $password = $this->askHidden(lang('Identity.cli.password'));

            if ($password !== $this->askHidden(lang('Identity.cli.passwordAgain'))) {
                CLI::error(lang('Identity.cli.mismatch'));

                return EXIT_ERROR;
            }
        }

        try {
            $user = service('accounts')->create(
                $username,
                $password,
                AccountService::ROLE_ADMIN,
                null,
                is_string($email) && $email !== '' ? $email : null,
            );
        } catch (IdentityException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::write(lang($admin ? 'Identity.cli.createdAdmin' : 'Identity.cli.createdMember', [$user->username]), 'green');

        return EXIT_SUCCESS;
    }

    /**
     * Asks without showing the typed text, using the terminal's "conceal" mode
     * (running stty would mean starting a process through a shell).
     */
    private function askHidden(string $label): string
    {
        CLI::print($label . ': ' . "\033[8m");
        $value = CLI::input();
        CLI::print("\033[0m");

        return $value;
    }
}
