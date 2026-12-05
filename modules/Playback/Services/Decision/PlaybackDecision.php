<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/**
 * The outcome for one request. An unplayable decision has an error code and no
 * outputs; its reasons still say what stood in the way.
 */
final readonly class PlaybackDecision
{
    /** @param list<ReasonCode> $reasons Why Direct Play is not possible */
    public function __construct(
        public PlaybackMode $mode,
        public array $reasons = [],
        public ?VideoOutput $video = null,
        public ?AudioOutput $audio = null,
        public ?SubtitleOutput $subtitle = null,
        public ?ReasonCode $error = null,
    ) {
    }
}
