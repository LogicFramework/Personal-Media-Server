<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;

final class PurgeMissing extends LibraryCommand
{
    protected $name        = 'library:purge-missing';
    protected $description = 'Removes the catalog entries of files marked missing.';
    protected $usage       = 'library:purge-missing <library id>';
    protected $arguments   = ['library id' => 'See library:list'];

    protected function perform(array $params): int
    {
        $count = service('libraries')->purgeMissing($this->id($params));
        CLI::write(lang('Library.cli.purged', [(string) $count]), 'green');

        return EXIT_SUCCESS;
    }
}
