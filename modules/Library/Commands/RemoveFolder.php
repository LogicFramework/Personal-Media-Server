<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;

final class RemoveFolder extends LibraryCommand
{
    protected $name        = 'library:remove-folder';
    protected $description = 'Removes a folder from its library. Media files are not touched.';
    protected $usage       = 'library:remove-folder <folder id> [--delete-entries]';
    protected $arguments   = ['folder id' => 'See library:list'];
    protected $options     = ['--delete-entries' => 'Also delete the catalog entries of its files'];

    protected function perform(array $params): int
    {
        service('libraries')->removeFolder($this->id($params), $this->flag($params, 'delete-entries'));
        CLI::write(lang('Library.cli.folderRemoved'), 'green');

        return EXIT_SUCCESS;
    }
}
