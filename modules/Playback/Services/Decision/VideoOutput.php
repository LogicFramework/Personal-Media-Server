<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class VideoOutput
{
    /** @param ?int $maxHeight Server's and client's height limit when transcoding; a smaller source keeps its size */
    public function __construct(
        public int $streamIndex,
        public TrackAction $action,
        public ?int $maxHeight = null,
    ) {
    }
}
