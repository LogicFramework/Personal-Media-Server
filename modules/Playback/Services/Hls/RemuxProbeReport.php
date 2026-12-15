<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

/** What a trial run of the stream preparation found out about one file. */
final readonly class RemuxProbeReport
{
    /**
     * @param array<int, int> $audioChannels channel count keyed by stream index
     * @param string          $reason        short code: ok, unreadable, no_video, cannot_start, ended, timeout
     */
    public function __construct(
        public bool $ok,
        public string $reason,
        public ?string $videoCodec,
        public array $audioChannels,
        public string $detail,
        public float $seconds,
    ) {
    }
}
