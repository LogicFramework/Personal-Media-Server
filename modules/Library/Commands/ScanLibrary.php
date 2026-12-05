<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;
use Modules\Library\Scan\ScanKind;

final class ScanLibrary extends LibraryCommand
{
    protected $name        = 'library:scan';
    protected $description = 'Queues a scan of a library; a jobs worker runs it.';
    protected $usage       = 'library:scan <library id> [--full] [--accept-empty]';
    protected $arguments   = ['library id' => 'See library:list'];
    protected $options     = [
        '--full'         => 'Read every file again',
        '--accept-empty' => 'Folders that are now empty were emptied on purpose: mark their files missing',
    ];

    protected function perform(array $params): int
    {
        $result = service('libraries')->requestScan(
            $this->id($params),
            $this->flag($params, 'full') ? ScanKind::Full : ScanKind::Incremental,
            $this->flag($params, 'accept-empty'),
        );

        CLI::write(lang($result->created ? 'Library.cli.queued' : 'Library.cli.alreadyQueued', [(string) $result->id]), $result->created ? 'green' : 'yellow');

        return $result->created ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
