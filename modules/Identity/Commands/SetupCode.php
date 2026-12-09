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
    protected $usage       = 'pms:setup:code';

    public function run(array $params): int
    {
        $code = service('firstSetup')->code();

        if ($code === null) {
            CLI::write(lang('Identity.setup.cliDone'));

            return EXIT_SUCCESS;
        }

        CLI::write(lang('Identity.setup.cliCode', [$code]), 'green');
        CLI::write(lang('Identity.setup.cliHint'));

        return EXIT_SUCCESS;
    }
}
