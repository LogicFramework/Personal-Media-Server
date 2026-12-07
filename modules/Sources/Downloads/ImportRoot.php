<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

use RuntimeException;

/**
 * The one folder the module may create files in (EXTERNAL-SOURCES §10, ADR-16). It creates new
 * files only: an existing file is never opened for writing, replaced or removed, and nothing
 * is created outside the folder, symbolic links included.
 */
final class ImportRoot
{
    private const ATTEMPTS = 100;

    /**
     * @param list<string> $mediaRoots the paths of every media root of the installation
     */
    public function __construct(private readonly string $path, private readonly array $mediaRoots = [])
    {
    }

    /**
     * @throws RuntimeException when the folder cannot be used
     */
    public function assertUsable(): string
    {
        $root = $this->path === '' ? false : realpath($this->path);

        if ($root === false || ! is_dir($root) || ! is_writable($root)) {
            throw new RuntimeException('The import root is not set, missing or not writable.');
        }

        // Another media root stays read-only: the import root may be one itself, but never inside or around one.
        foreach ($this->mediaRoots as $media) {
            $other = realpath($media);

            if ($other !== false && $other !== $root && (str_starts_with($other . '/', $root . '/') || str_starts_with($root . '/', $other . '/'))) {
                throw new RuntimeException('The import root overlaps another media root.');
            }
        }

        return $root;
    }

    /** Whether a folder lies inside the import root or around it. */
    public function overlaps(string $folder): bool
    {
        $root  = realpath($this->path);
        $other = realpath($folder);

        return $root !== false && $other !== false && (str_starts_with($other . '/', $root . '/') || str_starts_with($root . '/', $other . '/'));
    }

    /**
     * Puts a checked file into the import root under a new name. The staged file is left in
     * place for the caller to remove.
     *
     * @return string the path of the new file relative to the import root
     *
     * @throws RuntimeException when no new file could be created
     */
    public function place(string $staged, string $folder, string $base, string $extension): string
    {
        $root = $this->assertUsable();
        $dir  = $root;

        foreach (array_filter(explode('/', $folder), static fn (string $p): bool => $p !== '') as $part) {
            if ($part === '.' || $part === '..' || str_contains($part, '\\')) {
                throw new RuntimeException('A folder name is not usable.');
            }

            $dir .= '/' . $part;

            if (! is_dir($dir) && ! @mkdir($dir, 0775) && ! is_dir($dir)) {
                throw new RuntimeException('A folder could not be created.');
            }
        }

        $real = realpath($dir);

        // Nothing is made outside the root, whatever a link in between points at.
        if ($real === false || ! str_starts_with($real . '/', $root . '/')) {
            throw new RuntimeException('The folder leads outside the import root.');
        }

        for ($n = 0; $n < self::ATTEMPTS; $n++) {
            $name = $base . ($n === 0 ? '' : " ({$n})") . '.' . $extension;
            $dest = $real . '/' . $name;

            // A hard link fails when the name exists, so it can never replace anything.
            if (@link($staged, $dest)) {
                return ltrim(substr($dest, strlen($root)), '/');
            }

            if (file_exists($dest) || is_link($dest)) {
                continue;
            }

            // Another file system: copy into a file that must not exist yet ('x').
            $out = @fopen($dest, 'xb');

            if ($out === false) {
                continue;
            }

            $in = fopen($staged, 'rb');

            if ($in === false || stream_copy_to_stream($in, $out) !== filesize($staged) || ! fflush($out)) {
                fclose($out);

                if ($in !== false) {
                    fclose($in);
                }

                @unlink($dest); // the file this call created

                throw new RuntimeException('The file could not be copied.');
            }

            fclose($in);
            fclose($out);

            return ltrim(substr($dest, strlen($root)), '/');
        }

        throw new RuntimeException('No free name was found.');
    }
}
