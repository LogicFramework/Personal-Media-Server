<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use RuntimeException;

interface StreamInspector
{
    /**
     * @throws RuntimeException when the file cannot be read as media
     */
    public function inspect(string $path): MediaInfo;

    /**
     * Position of the last video keyframe at or before $positionMs, measured
     * from the start of the file. Stream copy can only start on a keyframe.
     *
     * @throws RuntimeException
     */
    public function keyframeAtOrBefore(string $path, int $positionMs): int;
}
