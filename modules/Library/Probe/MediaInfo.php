<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

final readonly class MediaInfo
{
    /**
     * @param string           $container FFprobe format name, for example "matroska,webm".
     * @param list<StreamInfo> $streams   Video, audio and subtitle streams. Cover art,
     *                                    attachments and data streams are left out.
     */
    public function __construct(
        public string $container,
        public ?int $durationMs,
        public ?int $bitrate,
        public array $streams,
    ) {
    }

    /**
     * @return list<StreamInfo>
     */
    public function streamsOfKind(StreamKind $kind): array
    {
        return array_values(array_filter($this->streams, static fn (StreamInfo $s): bool => $s->kind === $kind));
    }
}
