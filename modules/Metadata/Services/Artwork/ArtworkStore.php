<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use FilesystemIterator;
use InvalidArgumentException;
use Modules\Metadata\Exceptions\InvalidResponseException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Downloaded pictures, below <cache>/artwork. Nginx delivers them from there;
 * nothing is ever written under a media root.
 */
class ArtworkStore
{
    private const NAME = '#^artwork/[0-9a-f]{2}/[0-9a-f]{64}\.(?:jpg|png)$#D';

    /** A picture that was still being written when its writer stopped. */
    private const PARTIAL = '#^artwork/[0-9a-f]{2}/[0-9a-f]{64}\.(?:jpg|png)\.[0-9a-f]{12}\.part$#D';

    private const MAX_PIXELS_PER_SIDE = 8000;

    private readonly string $base;

    public function __construct(string $cachePath)
    {
        if (! str_starts_with($cachePath, '/') || rtrim($cachePath, '/') === '') {
            throw new InvalidArgumentException('pms.cachePath must be an absolute directory.');
        }

        $this->base = rtrim($cachePath, '/');
    }

    /**
     * @param string $key tells apart the pictures that are stored
     *
     * @return array{name: string, width: int, height: int}
     *
     * @throws InvalidResponseException when the bytes are not a JPEG or PNG picture
     */
    public function write(string $key, string $bytes): array
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $type = $info === false ? null : match ($info[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            default        => null,
        };

        if ($type === null || $info[0] < 1 || $info[1] < 1 || max($info[0], $info[1]) > self::MAX_PIXELS_PER_SIDE) {
            throw new InvalidResponseException('TMDB sent something that is not a usable picture.');
        }

        $hash      = hash('sha256', $key);
        $name      = 'artwork/' . substr($hash, 0, 2) . "/{$hash}.{$type}";
        $path      = $this->base . '/' . $name;
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('The artwork directory cannot be created.');
        }

        // Readers see the whole file or none of it.
        $partial = $path . '.' . bin2hex(random_bytes(6)) . '.part';

        if (@file_put_contents($partial, $bytes) !== strlen($bytes) || ! @rename($partial, $path)) {
            @unlink($partial);

            throw new RuntimeException('A picture cannot be written to the cache.');
        }

        // Nginx runs as another user.
        @chmod($path, 0644);

        return ['name' => $name, 'width' => $info[0], 'height' => $info[1]];
    }

    public function exists(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1 && is_file($this->base . '/' . $name);
    }

    public function delete(string $name): void
    {
        if ($this->exists($name)) {
            @unlink($this->base . '/' . $name);
        }
    }

    public function accelUri(string $name): string
    {
        return '/_cache/' . $name;
    }

    /**
     * Deletes the files that no image refers to, for example after a title was
     * deleted. Young ones are kept: their row may not be written yet. Only files
     * named the way this class names them are touched, so that a wrongly set
     * cache directory cannot lose anything else.
     *
     * @param array<string, mixed> $referenced by name
     *
     * @return int number of files deleted
     */
    public function sweep(array $referenced, int $olderThanSeconds = 3600): int
    {
        $root = $this->base . '/artwork';

        if (is_link($root) || ! is_dir($root)) {
            return 0;
        }

        $removed = 0;
        $files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $name = substr(str_replace('\\', '/', $file->getPathname()), strlen($this->base) + 1);

            if (
                ! $file->isLink() && $file->isFile() && ! isset($referenced[$name])
                && (preg_match(self::NAME, $name) === 1 || preg_match(self::PARTIAL, $name) === 1)
                && $file->getMTime() <= time() - $olderThanSeconds && @unlink($file->getPathname())
            ) {
                $removed++;
            }
        }

        return $removed;
    }
}
