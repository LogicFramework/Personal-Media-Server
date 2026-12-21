<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Nfo\NfoFile;
use Modules\Library\Recognition\ParsedName;

/**
 * A file whose name has been read and that waits to be linked to the catalog.
 */
final readonly class RecognizedFile
{
    /**
     * @param string       $relativePath Below the library folder.
     * @param NfoFile|null $nfo          Its own NFO file ("name.nfo", "movie.nfo"), if any (REC-08).
     * @param NfoFile|null $showNfo      The "tvshow.nfo" of its folder or one above, if any.
     */
    public function __construct(
        public int $id,
        public int $libraryId,
        public int $folderId,
        public string $relativePath,
        public ParsedName $parsed,
        public ?NfoFile $nfo = null,
        public ?NfoFile $showNfo = null,
    ) {
    }
}
