<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\LibraryException;

final class CreateLibrary extends LibraryCommand
{
    protected $name        = 'library:create';
    protected $description = 'Creates a library: mixed (movies and shows told apart automatically), movies or shows.';
    protected $usage       = 'library:create <name> <mixed|movies|shows> [--every <minutes>]';
    protected $arguments   = ['name' => 'Library name', 'kind' => 'mixed, movies or shows'];
    protected $options     = ['--every' => 'Scan automatically at this interval in minutes (at least 5)'];

    protected function perform(array $params): int
    {
        $kind  = LibraryKind::tryFrom((string) ($params[1] ?? '')) ?? throw new LibraryException('kind');
        $every = array_key_exists('every', $params) ? $params['every'] : CLI::getOption('every');

        if ($every !== null && ! ctype_digit((string) $every)) {
            throw new LibraryException('interval');
        }

        $library = service('libraries')->create((string) ($params[0] ?? ''), $kind, $every === null ? null : (int) $every);
        CLI::write(lang('Library.cli.created', [(string) $library->id, $library->name]), 'green');

        return EXIT_SUCCESS;
    }
}
