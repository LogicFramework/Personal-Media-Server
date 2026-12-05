<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** The streams of one media file. Attached pictures are not video streams. */
final readonly class MediaInfo
{
    public string $container;

    /**
     * @param list<VideoStream>   $videoStreams
     * @param list<AudioStream>   $audioStreams
     * @param list<SubtitleTrack> $subtitles
     */
    public function __construct(
        string $container,
        public array $videoStreams = [],
        public array $audioStreams = [],
        public array $subtitles = [],
    ) {
        $this->container = CodecName::container($container);
    }
}
