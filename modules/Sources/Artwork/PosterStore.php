<?php

declare(strict_types=1);

namespace Modules\Sources\Artwork;

use InvalidArgumentException;
use RuntimeException;

/**
 * The pictures of shows followed from a source, kept in their own folder of the cache so the
 * clean-up of the library's artwork never takes them. Only JPEG and PNG of a sane size.
 */
final class PosterStore
{
    private const MAX_SIDE = 8000;

    public function __construct(private readonly string $cachePath)
    {
        if (! str_starts_with($cachePath, '/') || rtrim($cachePath, '/') === '') {
            throw new InvalidArgumentException('pms.cachePath must be an absolute directory.');
        }
    }

    /** @return string the name to keep, "source-posters/<id>.jpg" */
    public function write(int $seriesId, string $bytes): string
    {
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $type = $info === false ? null : match ($info[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            default        => null,
        };

        if ($type === null || max($info[0], $info[1]) > self::MAX_SIDE || min($info[0], $info[1]) < 1) {
            throw new RuntimeException('Not a usable picture.');
        }

        $name      = "source-posters/{$seriesId}.{$type}";
        $directory = rtrim($this->cachePath, '/') . '/source-posters';

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('The poster folder cannot be created.');
        }

        $path    = rtrim($this->cachePath, '/') . '/' . $name;
        $partial = $path . '.' . bin2hex(random_bytes(6)) . '.part';

        if (@file_put_contents($partial, $bytes) !== strlen($bytes) || ! @rename($partial, $path)) {
            @unlink($partial);

            throw new RuntimeException('A poster cannot be written to the cache.');
        }

        @chmod($path, 0644);

        return $name;
    }

    public function exists(string $name): bool
    {
        return preg_match('#^source-posters/\d+\.(?:jpg|png)$#D', $name) === 1 && is_file(rtrim($this->cachePath, '/') . '/' . $name);
    }

    public function accelUri(string $name): string
    {
        return '/_cache/' . $name;
    }

    public function type(string $name): string
    {
        return str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg';
    }
}
