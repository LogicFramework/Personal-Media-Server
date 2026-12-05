<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

final readonly class FoundFile
{
    /**
     * @param string $relativePath Below the library folder, "/" separated.
     * @param int    $modifiedAt   Unix time in seconds.
     */
    public function __construct(
        public string $relativePath,
        public int $size,
        public int $modifiedAt,
    ) {
    }
}
