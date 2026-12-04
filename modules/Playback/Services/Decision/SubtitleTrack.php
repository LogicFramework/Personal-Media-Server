<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** An embedded or external subtitle of a media file. */
final readonly class SubtitleTrack
{
    public function __construct(
        public int $id,
        public bool $isText,
    ) {
    }
}
