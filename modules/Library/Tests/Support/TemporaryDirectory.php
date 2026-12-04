<?php

declare(strict_types=1);

namespace Modules\Library\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * A throwaway directory standing in for a media folder.
 */
final class TemporaryDirectory
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir() . '/pms-test-' . bin2hex(random_bytes(8));

        if (! mkdir($this->path)) {
            throw new RuntimeException('Cannot create a temporary directory.');
        }
    }

    public function file(string $relative, string $content = ''): string
    {
        $path = $this->path . '/' . $relative;

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }

        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Content and modification time of every file, to prove nothing was written.
     *
     * @return array<string, string>
     */
    public function snapshot(): array
    {
        clearstatcache();
        $snapshot = [];

        foreach ($this->entries() as $entry) {
            $snapshot[$entry->getPathname()] = $entry->isFile()
                ? $entry->getMTime() . ':' . hash_file('sha256', $entry->getPathname())
                : 'directory';
        }

        ksort($snapshot);

        return $snapshot;
    }

    public function remove(): void
    {
        foreach ($this->entries() as $entry) {
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->path);
    }

    private function entries(): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
    }
}
