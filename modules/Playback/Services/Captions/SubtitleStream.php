<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

/** A subtitle stream inside a video file. */
final readonly class SubtitleStream
{
    public function __construct(
        public int $index,
        public string $codec,
        public ?string $language,
        public ?string $title,
        public bool $forced,
        public bool $isText,
    ) {
    }
}
