<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A movie or episode that a media file plays.
 */
final readonly class PlayedTitle
{
    /**
     * @param int|null $durationMs     of the file
     * @param int|null $nextPartFileId the file of the following part, when this one is not the last
     */
    public function __construct(
        public int $titleId,
        public ?int $durationMs,
        public ?int $nextPartFileId,
    ) {
    }
}
