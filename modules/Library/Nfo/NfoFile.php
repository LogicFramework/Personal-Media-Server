<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

/**
 * An NFO file found next to a video, and what was read from it.
 */
final readonly class NfoFile
{
    /**
     * @param string        $relativePath Below the library folder.
     * @param NfoInfo|null  $info         null when it could not be used
     * @param string|null   $problem      Why it could not: an NfoException reason.
     */
    public function __construct(
        public string $relativePath,
        public ?NfoInfo $info,
        public ?string $problem = null,
    ) {
    }
}
