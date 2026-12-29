<?php

declare(strict_types=1);

namespace Modules\Identity\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Prints the code that opens the browser setup (ACC-02). Whoever can run this on the
 * server may create the first administrator; nobody else can.
 */
class SetupCode extends BaseCommand
{
    protected $group       = 'PMS';
    protected $name        = 'pms:setup:code';
    protected $description = 'Prints the code for creating the first administrator in the browser.';
    protected $usage       = 'pms:setup:code [--link] [--base <address>]';
    protected $options     = [
        '--link' => 'Print only the setup link, with the code after the #; nothing when the setup is done.',
        '--base' => 'With --link: the address of this server, for a whole link instead of the path.',
    ];

    public function run(array $params): int
    {
        $code = service('firstSetup')->code();

        if (array_key_exists('link', $params) || CLI::getOption('link') !== null) {
            if ($code !== null) {
                $base = $params['base'] ?? CLI::getOption('base');

                // Plain output: scripts read it.
                CLI::print(rtrim(is_string($base) ? $base : '', '/') . '/setup#code=' . $code . PHP_EOL);
            }

            return EXIT_SUCCESS;
        }

        if ($code === null) {
            CLI::write(lang('Identity.setup.cliDone'));

            return EXIT_SUCCESS;
        }

        CLI::write(lang('Identity.setup.cliCode', [$code]), 'green');
        CLI::write(lang('Identity.setup.cliHint'));

        return EXIT_SUCCESS;
    }
}
