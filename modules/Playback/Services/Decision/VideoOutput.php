<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class VideoOutput
{
    /** @param ?int $maxHeight Output height ceiling when transcoding */
    public function __construct(
        public int $streamIndex,
        public TrackAction $action,
        public ?int $maxHeight = null,
    ) {
    }
}
