<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use App\Support\Demo;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Services\Tmdb\TmdbMapper;

/**
 * Small covers of TMDB records that are not titles of this server: those an administrator
 * chooses between (the correction page) and those of a person's filmography. The browser never
 * talks to TMDB (MET-02): the server fetches one small picture, keeps it for a while in its
 * cache folder and serves it from there. Nothing here is catalog data.
 */
class CandidatePosters
{
    private const SIZE     = 'w185';
    private const KEEP_FOR = 1_209_600; // 14 days

    public function __construct(
        private readonly ImageDownloader $downloader,
        private readonly Metadata $config,
        private readonly string $directory,
    ) {
    }

    /**
     * @param string $file the file name of a TMDB image path, such as "abc123.jpg"
     *
     * @return string|null the picture's bytes; null for a name that is not a TMDB poster or
     *                     a picture TMDB cannot deliver now
     */
    public function bytes(string $file): ?string
    {
        if (! self::isFile($file)) {
            return null;
        }

        $cached = $this->directory . DIRECTORY_SEPARATOR . $file;

        if (is_file($cached)) {
            $body = file_get_contents($cached);

            return $body === false ? null : $body;
        }

        // The public demo asks nothing outside: only what is already kept is served.
        if (Demo::on()) {
            return null;
        }

        try {
            $body = $this->downloader->download(rtrim($this->config->imageBaseUrl, '/') . '/' . self::SIZE . '/' . $file);
        } catch (MetadataException) {
            return null;
        }

        $this->keep($cached, $body);

        return $body;
    }

    public static function isFile(string $file): bool
    {
        return TmdbMapper::isImagePath('/' . $file) && ! str_ends_with($file, '.svg');
    }

    public static function contentType(string $file): string
    {
        return str_ends_with($file, '.png') ? 'image/png' : 'image/jpeg';
    }

    private function keep(string $path, string $body): void
    {
        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0775, true) && ! is_dir($this->directory)) {
            return;
        }

        $this->prune();
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($temporary, $body) !== false) {
            @rename($temporary, $path);
        }
    }

    /** Only this folder, only its own files, only old ones. */
    private function prune(): void
    {
        $limit = time() - self::KEEP_FOR;

        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $old) {
            if (is_file($old) && filemtime($old) < $limit) {
                @unlink($old);
            }
        }
    }
}
