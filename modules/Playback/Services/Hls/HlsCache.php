<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Layout: <cache>/hls/<session id>/<generation>/. Everything below "hls" is
 * derived data and may be deleted at any time.
 */
final class HlsCache
{
    private readonly string $base;

    public function __construct(string $cachePath)
    {
        if (! str_starts_with($cachePath, '/') || rtrim($cachePath, '/') === '') {
            throw new InvalidArgumentException('pms.cachePath must be an absolute directory.');
        }

        $this->base = rtrim($cachePath, '/') . '/hls';
    }

    public function basePath(): string
    {
        return $this->base;
    }

    public function directory(string $sessionId, int $generation): string
    {
        return $this->sessionDirectory($sessionId) . '/' . $generation;
    }

    /** Removes any earlier run of the session and returns an empty directory. */
    public function prepare(string $sessionId, int $generation): string
    {
        $this->delete($sessionId);
        $directory = $this->directory($sessionId, $generation);

        // Nginx reads these files as another user.
        if (! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the stream cache directory.');
        }

        return $directory;
    }

    /** X-Accel-Redirect target. */
    public function accelUri(string $sessionId, int $generation, string $file): string
    {
        return '/_cache/hls/' . $sessionId . '/' . $generation . '/' . $file;
    }

    public function delete(string $sessionId): void
    {
        $this->remove($this->sessionDirectory($sessionId));
    }

    public function clear(): void
    {
        $this->remove($this->base);
    }

    public function bytes(): int
    {
        if (! is_dir($this->base)) {
            return 0;
        }

        $bytes = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS)) as $file) {
            // FFmpeg renames temporary files while this runs.
            $bytes += (int) @filesize($file->getPathname());
        }

        return $bytes;
    }

    private function sessionDirectory(string $sessionId): string
    {
        if (preg_match('/^[0-9a-f-]{36}$/D', $sessionId) !== 1) {
            throw new InvalidArgumentException('Invalid session id.');
        }

        return $this->base . '/' . $sessionId;
    }

    private function remove(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }
}
