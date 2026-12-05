<?php

declare(strict_types=1);

namespace Modules\Library\Support;

/**
 * The allow-listed media roots (pms.mediaRoots) and the folders below them
 * (LIB-02, ADR-11). Only reads the file system.
 */
final class MediaRoots
{
    /** @var array<string, string> */
    private array $roots = [];

    /**
     * @param string $mediaRoots "key:/absolute/path" pairs, comma separated.
     */
    public function __construct(string $mediaRoots)
    {
        foreach (array_filter(array_map(trim(...), explode(',', $mediaRoots))) as $pair) {
            [$key, $path] = array_pad(explode(':', $pair, 2), 2, '');

            if (preg_match('/^[a-z0-9_-]+$/D', $key) === 1 && str_starts_with($path, '/')) {
                $this->roots[$key] = rtrim($path, '/') ?: '/';
            }
        }
    }

    public function has(string $rootKey): bool
    {
        return isset($this->roots[$rootKey]);
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->roots);
    }

    /**
     * The configured path of a folder, without looking at the file system.
     */
    public function configuredPath(string $rootKey, string $relativePath): ?string
    {
        if (! isset($this->roots[$rootKey])) {
            return null;
        }

        return $relativePath === '' ? $this->roots[$rootKey] : rtrim($this->roots[$rootKey], '/') . '/' . $relativePath;
    }

    /**
     * A directory that is provably inside the root, with all symbolic links
     * resolved. Null when it cannot be proven: unknown root, traversal, a link
     * leading outside, or nothing there.
     *
     * @param string $relativePath "/" separated; empty for the root itself.
     */
    public function resolveFolder(string $rootKey, string $relativePath): ?ResolvedFolder
    {
        if (! isset($this->roots[$rootKey]) || str_contains($relativePath, "\0")) {
            return null;
        }

        // Rejects absolute paths and traversal.
        if ($relativePath !== '' && array_intersect(explode('/', $relativePath), ['', '.', '..']) !== []) {
            return null;
        }

        clearstatcache(true);
        $root = realpath($this->roots[$rootKey]);

        if ($root === false) {
            return null;
        }

        $real = $relativePath === '' ? $root : realpath(rtrim($root, '/') . '/' . $relativePath);

        if ($real === false || ! self::isInside($real, $root) || ! is_dir($real)) {
            return null;
        }

        return new ResolvedFolder(
            $rootKey,
            $real === $root ? '' : substr($real, strlen(rtrim($root, '/')) + 1),
            $real,
            $root,
        );
    }

    /** Whether a path is the directory itself or lies below it. Both must be resolved. */
    public static function isInside(string $path, string $directory): bool
    {
        return $path === $directory || str_starts_with($path, rtrim($directory, '/') . '/');
    }
}
