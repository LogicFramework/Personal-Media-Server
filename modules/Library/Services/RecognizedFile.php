<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Recognition\ParsedName;

/**
 * A file whose name has been read and that waits to be linked to the catalog.
 */
final readonly class RecognizedFile
{
    /**
     * @param string $relativePath Below the library folder.
     */
    public function __construct(
        public int $id,
        public int $libraryId,
        public int $folderId,
        public string $relativePath,
        public ParsedName $parsed,
    ) {
    }
}
