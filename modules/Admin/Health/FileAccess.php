<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

/**
 * What the current account may do with a path, asked without writing anything.
 * Not final, so that tests can describe permissions they cannot create.
 */
class FileAccess
{
    public function isDirectory(string $path): bool
    {
        clearstatcache(true, $path);

        // Suppressed here and below: open_basedir answers with a warning (OpenBasedirCheck says why).
        return @is_dir($path);
    }

    /** Whether the directory can be listed and entered. */
    public function isReadableDirectory(string $path): bool
    {
        if (! @is_readable($path) || ! @is_executable($path)) {
            return false;
        }

        $handle = @opendir($path);

        if ($handle === false) {
            return false;
        }

        closedir($handle);

        return true;
    }

    /** Asks the kernel, so read-only mounts count. */
    public function isWritable(string $path): bool
    {
        clearstatcache(true, $path);

        return @is_writable($path);
    }

    /**
     * Paths of the first entries of a directory.
     *
     * @return list<string>
     */
    public function entries(string $directory, int $limit): array
    {
        $handle = @opendir($directory);

        if ($handle === false) {
            return [];
        }

        $entries = [];

        while (count($entries) < $limit && ($name = readdir($handle)) !== false) {
            if ($name !== '.' && $name !== '..') {
                $entries[] = rtrim($directory, '/') . '/' . $name;
            }
        }

        closedir($handle);

        return $entries;
    }

    /** The content of a small file, or null if it cannot be read. */
    public function read(string $path): ?string
    {
        $content = @is_file($path) ? @file_get_contents($path, length: 65536) : false;

        return $content === false ? null : $content;
    }

    /**
     * Free and total bytes of the file system a path is on, or null if it cannot be told.
     *
     * @return array{free: float, total: float}|null
     */
    public function space(string $path): ?array
    {
        $free  = @disk_free_space($path);
        $total = @disk_total_space($path);

        return $free === false || $total === false || $total <= 0 ? null : ['free' => $free, 'total' => $total];
    }

    /** The path with all links resolved, or null if there is nothing there. */
    public function realPath(string $path): ?string
    {
        $real = @realpath($path);

        return $real === false ? null : $real;
    }
}
