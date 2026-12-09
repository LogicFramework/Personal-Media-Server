<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\LibraryException;

final class SetLibraryKind extends LibraryCommand
{
    protected $name        = 'library:kind';
    protected $description = 'Changes what a library holds and queues a full scan to read its files again.';
    protected $usage       = 'library:kind <library id> <mixed|movies|shows>';
    protected $arguments   = ['library id' => 'See library:list', 'kind' => 'mixed, movies or shows'];

    protected function perform(array $params): int
    {
        $kind   = LibraryKind::tryFrom((string) ($params[1] ?? '')) ?? throw new LibraryException('kind');
        $result = service('libraries')->changeKind($this->id($params), $kind);

        CLI::write(lang($result->created ? 'Library.cli.queued' : 'Library.cli.alreadyQueued', [(string) $result->id]), $result->created ? 'green' : 'yellow');

        return EXIT_SUCCESS;
    }
}
