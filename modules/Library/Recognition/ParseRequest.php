<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

final readonly class ParseRequest
{
    /**
     * @param string $relativePath Path below the library folder, "/" separated. Folder
     *                             names are used for recognition; the root must not be part of it.
     */
    public function __construct(
        public string $relativePath,
        public LibraryKind $libraryKind,
    ) {
    }
}
