<?php

declare(strict_types=1);

namespace Modules\Playback\Tests\Support;

use Closure;
use Modules\Playback\Services\Hls\MediaInfo;
use Modules\Playback\Services\Hls\StreamInspector;

/** H.264 with one stereo track and a keyframe every two seconds. */
final class FakeInspector implements StreamInspector
{
    /** Runs during inspection, like something that happens while a file is probed. */
    public ?Closure $during = null;

    public function inspect(string $path): MediaInfo
    {
        if ($this->during !== null) {
            ($this->during)();
        }

        return new MediaInfo('h264', [1 => 2]);
    }

    public function subtitleStartMs(string $path, string $demuxer): int
    {
        return 0;
    }

    public function keyframeAtOrBefore(string $path, int $positionMs): int
    {
        return $positionMs - ($positionMs % 2000);
    }
}
