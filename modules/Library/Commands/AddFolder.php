<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;

final class AddFolder extends LibraryCommand
{
    protected $name        = 'library:add-folder';
    protected $description = 'Adds a folder below an allow-listed media root to a library.';
    protected $usage       = 'library:add-folder <library id> <root key> [path below the root]';
    protected $arguments   = ['library id' => 'See library:list', 'root key' => 'A key of pms.mediaRoots', 'path' => 'Omit for the whole root'];

    protected function perform(array $params): int
    {
        $folder = service('libraries')->addFolder($this->id($params), (string) ($params[1] ?? ''), (string) ($params[2] ?? ''));
        CLI::write(lang('Library.cli.folderAdded', [(string) $folder->id, $folder->label()]), 'green');

        return EXIT_SUCCESS;
    }
}
