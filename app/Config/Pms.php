<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Pms extends BaseConfig
{
    /**
     * Allow-listed media roots as "key:/absolute/path" pairs, comma separated.
     * Each key needs a matching internal Nginx location /_media/<key>/.
     */
    public string $mediaRoots = '';

    /** A playback grant expires after this many seconds without a request. */
    public int $grantIdleSeconds = 14400;

    /** A playback grant never lives longer than this many seconds. */
    public int $grantLifetimeSeconds = 86400;

    /** Directory for derived files; Nginx serves it as /_cache/. */
    public string $cachePath = '';

    public string $ffmpegPath = 'ffmpeg';
    public string $ffprobePath = 'ffprobe';

    /** Simultaneous remux or audio transcode processes. */
    public int $maxStreams = 2;

    /** FFmpeg is stopped when a stream receives no request for this long. */
    public int $streamIdleSeconds = 90;

    /** A finished stream's files are kept this long after the last request. */
    public int $completedCacheSeconds = 1800;

    /** Input read rate as a multiple of playback speed; 0 means unlimited. */
    public float $readRate = 8.0;

    /** Seconds of media read at full speed before the rate limit applies. */
    public int $readRateBurstSeconds = 60;

    /** No new stream starts while the HLS cache is at or above this size. */
    public int $cacheLimitBytes = 21_474_836_480;

    /** Serves the design preview with sample data under /preview. Not for production. */
    public bool $uiPreview = false;
}
