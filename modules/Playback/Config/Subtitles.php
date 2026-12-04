<?php

declare(strict_types=1);

namespace Modules\Playback\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Reads the shared "pms." environment settings of docs/DEPLOYMENT.md.
 */
class Subtitles extends BaseConfig
{
    public string $cachePath = '';

    /** Media roots as "key:/absolute/path" pairs, comma separated. */
    public string $mediaRoots = '';

    public string $ffmpegPath = 'ffmpeg';

    public string $ffprobePath = 'ffprobe';

    /** Limit for reading one video file to extract a subtitle stream. */
    public int $extractTimeoutSeconds = 1800;

    public function __construct()
    {
        parent::__construct();

        foreach (['cachePath', 'mediaRoots', 'ffmpegPath', 'ffprobePath'] as $name) {
            // Compose passes underscores; .env files use dots.
            $this->{$name} = (string) (env('pms.' . $name) ?? env('pms_' . $name) ?? $this->{$name});
        }
    }

    /**
     * @return list<string>
     */
    public function mediaRootPaths(): array
    {
        $paths = [];

        foreach (array_filter(array_map('trim', explode(',', $this->mediaRoots))) as $pair) {
            $paths[] = explode(':', $pair, 2)[1] ?? $pair;
        }

        return $paths;
    }
}
