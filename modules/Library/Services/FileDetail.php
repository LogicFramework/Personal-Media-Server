<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Recognition\ParsedName;

/**
 * What an administrator correcting a match is shown about a file.
 */
final readonly class FileDetail
{
    /**
     * @param string          $folder The library folder, as root key and path below it.
     * @param ParsedName|null $parsed null while the name has not been read
     */
    public function __construct(
        public int $id,
        public int $libraryId,
        public string $libraryName,
        public LibraryKind $libraryKind,
        public string $folder,
        public string $relativePath,
        public string $status,
        public MatchState $state,
        public ?ParsedName $parsed,
    ) {
    }
}
