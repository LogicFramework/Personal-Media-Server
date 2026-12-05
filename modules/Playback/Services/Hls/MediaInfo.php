<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/** The few facts the stream supervisor needs about a file. */
final readonly class MediaInfo
{
    /**
     * @param array<int, int> $audioChannels channel count keyed by stream index, in file order
     */
    public function __construct(
        public ?string $videoCodec,
        public array $audioChannels,
    ) {
    }
}
