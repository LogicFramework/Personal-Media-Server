<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;

final class ListLibraries extends LibraryCommand
{
    protected $name        = 'library:list';
    protected $description = 'Lists libraries and their folders.';
    protected $usage       = 'library:list';

    protected function perform(array $params): int
    {
        $libraries = service('libraries');
        $all       = $libraries->all();

        if ($all === []) {
            CLI::write(lang('Library.cli.none'));
        }

        foreach ($all as $library) {
            CLI::write(lang('Library.cli.library', [(string) $library->id, $library->name, $library->kind->value]));

            foreach ($libraries->folders($library->id) as $folder) {
                CLI::write('  ' . lang('Library.cli.folder', [(string) $folder->id, $folder->label()]));
            }
        }

        return EXIT_SUCCESS;
    }
}
