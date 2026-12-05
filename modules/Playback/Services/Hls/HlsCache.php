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
    private const SESSION_ID = '/^[0-9a-f-]{36}$/D';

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
        return $this->size($this->base);
    }

    public function sessionBytes(string $sessionId): int
    {
        return $this->size($this->sessionDirectory($sessionId));
    }

    /**
     * Sessions that have files in the cache.
     *
     * @return list<string>
     */
    public function sessionIds(): array
    {
        if (! is_dir($this->base)) {
            return [];
        }

        $ids = [];

        foreach (new FilesystemIterator($this->base) as $item) {
            if ($item->isDir() && preg_match(self::SESSION_ID, $item->getFilename()) === 1) {
                $ids[] = $item->getFilename();
            }
        }

        return $ids;
    }

    private function size(string $directory): int
    {
        if (! is_dir($directory)) {
            return 0;
        }

        // The supervisor runs for a long time and files grow underneath it.
        clearstatcache();
        $bytes = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            // FFmpeg renames temporary files while this runs.
            $bytes += (int) @filesize($file->getPathname());
        }

        return $bytes;
    }

    private function sessionDirectory(string $sessionId): string
    {
        if (preg_match(self::SESSION_ID, $sessionId) !== 1) {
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
