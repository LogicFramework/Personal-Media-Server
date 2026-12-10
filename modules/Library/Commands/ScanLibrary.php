<?php

declare(strict_types=1);

namespace Modules\Library\Commands;

use CodeIgniter\CLI\CLI;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Services\LibraryException;

final class ScanLibrary extends LibraryCommand
{
    protected $name        = 'library:scan';
    protected $description = 'Queues a scan of a library; a jobs worker runs it.';
    protected $usage       = 'library:scan <library id> [--full] [--accept-empty [folder id,...]]';
    protected $arguments   = ['library id' => 'See library:list'];
    protected $options     = [
        '--full'         => 'Read every file again',
        '--accept-empty' => 'The named folders (see library:list) were emptied on purpose: mark their files missing. The ids may be left out when the library has one folder',
    ];

    protected function perform(array $params): int
    {
        $id     = $this->id($params);
        $result = service('libraries')->requestScan(
            $id,
            $this->flag($params, 'full') ? ScanKind::Full : ScanKind::Incremental,
            $this->flag($params, 'accept-empty') ? $this->emptied($id, $params) : [],
        );

        CLI::write(lang($result->created ? 'Library.cli.queued' : 'Library.cli.alreadyQueued', [(string) $result->id]), $result->created ? 'green' : 'yellow');

        return $result->created ? EXIT_SUCCESS : EXIT_ERROR;
    }

    /**
     * The folders --accept-empty names. Without a name it means the only folder
     * of the library; with several, a bare flag would trust one that is merely
     * not mounted.
     *
     * @param array<int|string, string|null> $params
     *
     * @return list<int>
     *
     * @throws LibraryException
     */
    private function emptied(int $libraryId, array $params): array
    {
        $value = $params['accept-empty'] ?? CLI::getOption('accept-empty');

        if (! is_string($value) || $value === '') {
            $folders = service('libraries')->folders($libraryId);

            return match (count($folders)) {
                0       => [],
                1       => [$folders[0]->id],
                default => throw new LibraryException('nameEmptyFolder'),
            };
        }

        $ids = explode(',', $value);

        foreach ($ids as $id) {
            if (! ctype_digit($id)) {
                throw new LibraryException('unknownFolder');
            }
        }

        return array_map(intval(...), $ids);
    }
}
