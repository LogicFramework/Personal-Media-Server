<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/** The few facts the stream supervisor needs about a file. */
final readonly class MediaInfo
{
    /**
     * @param array<int, int> $audioChannels channel count keyed by stream index, in file order
     * @param list<int>       $aacStreams    indexes of the audio streams that are AAC
     */
    public function __construct(
        public ?string $videoCodec,
        public array $audioChannels,
        public array $aacStreams = [],
    ) {
    }
}
