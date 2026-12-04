<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

/** What the server is willing to do. Defaults follow ADR-12 and PLY-03. */
final readonly class ServerPolicy
{
    public function __construct(
        public bool $audioTranscodeEnabled = true,
        public bool $videoTranscodeEnabled = false,
        public int $videoTranscodeMaxHeight = 1080,
        public bool $allow4kTranscode = false,
    ) {
    }
}
