<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

final readonly class ConvertedSubtitle
{
    /**
     * @param string      $path     the WebVTT file in the cache
     * @param string|null $encoding source encoding; null when served from the cache
     */
    public function __construct(
        public string $path,
        public bool $cached,
        public ?string $encoding = null,
        public ?string $encodingReason = null,
        public ?int $cues = null,
    ) {
    }
}
