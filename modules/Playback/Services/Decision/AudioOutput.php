<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

final readonly class AudioOutput
{
    /**
     * @param ?string $codec    Target codec when transcoding
     * @param ?int    $channels Target channel count when transcoding
     */
    public function __construct(
        public int $streamIndex,
        public TrackAction $action,
        public ?string $codec = null,
        public ?int $channels = null,
    ) {
    }
}
