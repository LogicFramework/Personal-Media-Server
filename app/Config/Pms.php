<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Pms extends BaseConfig
{
    /**
     * Public read-only demo (PMS_DEMO=1): visitors sign in as `demo` and change
     * nothing. Off by default and never changeable from the web.
     */
    public bool $demo = false;

    /** Password of the demo account (PMS_DEMO_PASSWORD); the sign-in form shows it. */
    public string $demoPassword = '';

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

    /** The file in which the backup loop of the Docker image records its last run; empty elsewhere. */
    public string $backupStatusPath = '';

    /**
     * Where downloaded subtitles are kept: the application's own storage, never
     * below a media root. Empty means writable/subtitles.
     */
    public string $subtitlesPath = '';

    public string $ffmpegPath = 'ffmpeg';
    public string $ffprobePath = 'ffprobe';

    /** util-linux setpriv, which ties FFmpeg's life to the supervisor's; empty disables. */
    public string $setprivPath = 'setpriv';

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

    /**
     * Google Cast in the web player. Off by default: it loads a script from
     * gstatic.com. An administrator switches it on in Settings.
     */
    public bool $castEnabled = false;

    /** Device profile casts are prepared for: chromecast_google_tv or google_tv_streamer. */
    public string $castDevice = 'chromecast_google_tv';

    /** The HTTPS certificate comes from a private authority, which no Cast device trusts. */
    public bool $castPrivateCertificate = false;

    /**
     * Converting the video itself (PLY-03). Off by default: it takes far more CPU
     * than anything else here. An administrator switches it on in Settings.
     */
    public bool $videoTranscodeEnabled = false;

    /** Tallest picture a conversion produces: 720 or 1080. */
    public int $videoTranscodeMaxHeight = 1080;

    /** software, vaapi (Intel Quick Sync and AMD) or nvenc (NVIDIA). Falls back to software. */
    public string $videoEncoder = 'software';

    /** Render node VAAPI encodes with. */
    public string $videoAccelDevice = '/dev/dri/renderD128';

    /** Simultaneous video conversions; they also count as streams (maxStreams). */
    public int $maxVideoTranscodes = 1;

    /** Most threads a conversion uses for decoding and encoding; 0 leaves it to FFmpeg. */
    public int $videoThreads = 0;

    /** Serves the design preview with sample data under /preview. Not for production. */
    public bool $uiPreview = false;

    /** At or above this size the largest running stream is stopped. */
    public int $cacheHardLimitBytes = 26_843_545_600;

    /** A running FFmpeg whose files do not change for this long is stopped as failed. */
    public int $streamStallSeconds = 120;

    public function subtitleStore(): string
    {
        return rtrim($this->subtitlesPath !== '' ? $this->subtitlesPath : WRITEPATH . 'subtitles', '/');
    }
}
