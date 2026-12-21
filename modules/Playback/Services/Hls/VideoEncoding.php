<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use Modules\Playback\Services\Hls\VideoEncoder;

/** How one stream converts its video. */
final readonly class VideoEncoding
{
    /** @param int $maxHeight the picture fits a 16:9 box of this height and is never enlarged */
    public function __construct(
        public VideoEncoder $encoder,
        public int $maxHeight,
        public ?ImageSubtitle $subtitle = null,
    ) {
    }
}
