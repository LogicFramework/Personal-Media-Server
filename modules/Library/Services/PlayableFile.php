<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/** A media file an account may currently play. */
final readonly class PlayableFile
{
    /**
     * @param string $relativePath Below the media root.
     * @param string $status       media_files.status
     * @param bool   $isProbed     Whether technical data has been read successfully.
     */
    public function __construct(
        public int $id,
        public string $rootKey,
        public string $relativePath,
        public string $status,
        public bool $isProbed,
        public ?string $container,
        public ?int $durationMs,
    ) {
    }
}
