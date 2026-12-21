<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Grants;

/**
 * Turns a (root key, relative path) pair into a file that is provably inside an
 * allow-listed media root. Read-only: never writes to media folders.
 */
final class MediaPathResolver
{
    /** @var array<string, string> */
    private array $roots = [];

    public function __construct(string $mediaRoots)
    {
        foreach (array_filter(array_map('trim', explode(',', $mediaRoots))) as $pair) {
            [$key, $path] = array_pad(explode(':', $pair, 2), 2, '');

            if (preg_match('/^[a-z0-9_-]+$/D', $key) === 1 && str_starts_with($path, '/')) {
                $this->roots[$key] = $path;
            }
        }
    }

    /**
     * @return list<string> the configured root directories
     */
    public function rootPaths(): array
    {
        return array_values($this->roots);
    }

    /** The file at an absolute path, when it lies inside one of the roots. */
    public function locate(string $absolutePath): ?MediaFile
    {
        foreach ($this->roots as $key => $root) {
            $prefix = rtrim($root, '/') . '/';

            if (str_starts_with($absolutePath, $prefix)) {
                $file = $this->resolve($key, substr($absolutePath, strlen($prefix)));

                if ($file !== null) {
                    return $file;
                }
            }
        }

        return null;
    }

    public function resolve(string $rootKey, string $relativePath): ?MediaFile
    {
        if (! isset($this->roots[$rootKey]) || str_contains($relativePath, "\0")) {
            return null;
        }

        // Rejects empty and absolute paths as well as traversal.
        if (array_intersect(explode('/', $relativePath), ['', '.', '..']) !== []) {
            return null;
        }

        // Suppressed: outside open_basedir these raise a warning, which would end the request.
        $root = @realpath($this->roots[$rootKey]);

        if ($root === false) {
            return null;
        }

        // realpath() follows symlinks, so a link leaving the root fails the prefix test.
        $real   = @realpath($root . '/' . $relativePath);
        $prefix = rtrim($root, '/') . '/';

        if ($real === false || ! str_starts_with($real, $prefix) || ! @is_file($real)) {
            return null;
        }

        return new MediaFile($rootKey, substr($real, strlen($prefix)), $real);
    }
}
