<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** Null selects the default audio track and no subtitle. */
final readonly class RequestedTracks
{
    public function __construct(
        public ?int $audioStreamIndex = null,
        public ?int $subtitleId = null,
    ) {
    }
}
