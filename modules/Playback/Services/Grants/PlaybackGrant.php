<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Grants;

/** What a valid token currently entitles its holder to. */
final readonly class PlaybackGrant
{
    public function __construct(
        public string $id,
        public string $mode,
        public string $status,
        public int $generation,
        public MediaFile $file,
        public ?int $mediaFileId = null,
        public ?int $profileId = null,
        public string $target = 'browser',
        public ?int $userId = null,
    ) {
    }
}
