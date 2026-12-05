<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;

final class DeleteLibrary extends LibraryCommand
{
    protected $name        = 'library:delete';
    protected $description = 'Deletes a library. Media files are not touched.';
    protected $usage       = 'library:delete <library id> [--delete-entries]';
    protected $arguments   = ['library id' => 'See library:list'];
    protected $options     = ['--delete-entries' => 'Also delete the catalog entries of its files'];

    protected function perform(array $params): int
    {
        service('libraries')->delete($this->id($params), $this->flag($params, 'delete-entries'));
        CLI::write(lang('Library.cli.deleted'), 'green');

        return EXIT_SUCCESS;
    }
}
