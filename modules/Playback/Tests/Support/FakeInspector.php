<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

use Modules\Playback\Services\Hls\MediaInfo;
use Modules\Playback\Services\Hls\StreamInspector;

/** H.264 with one stereo track and a keyframe every two seconds. */
final class FakeInspector implements StreamInspector
{
    public function inspect(string $path): MediaInfo
    {
        return new MediaInfo('h264', [1 => 2]);
    }

    public function keyframeAtOrBefore(string $path, int $positionMs): int
    {
        return $positionMs - ($positionMs % 2000);
    }
}
