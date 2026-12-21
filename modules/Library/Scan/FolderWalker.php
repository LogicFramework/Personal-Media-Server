<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

use Closure;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Support\ResolvedFolder;
use Modules\Library\Support\VideoFiles;

/**
 * Lists the video and NFO files of one library folder. Only lists and stats; whatever
 * cannot be examined is reported as unknown rather than as absent (LIB-05).
 */
final class FolderWalker
{
    private const MAX_DEPTH = 32;

    public function __construct(private readonly IgnoreRules $rules)
    {
    }

    /**
     * @param Closure(): void|null $tick Called once per directory; may throw to stop.
     *
     * @return WalkResult|null null when the folder itself cannot be listed
     */
    public function walk(ResolvedFolder $folder, ?Closure $tick = null): ?WalkResult
    {
        clearstatcache(true);
        $entries = $this->list($folder->path);

        if ($entries === null) {
            return null;
        }

        $files = $nfos = $unknown = $errors = [];
        $stack = [[$folder->path, '', $entries, [$folder->path]]];

        while ($stack !== []) {
            [$directory, $prefix, $entries, $ancestors] = array_pop($stack);

            if ($tick !== null) {
                $tick();
            }

            foreach ($entries as $name) {
                $path     = $directory . '/' . $name;
                $relative = $prefix . $name;

                // The database stores text, and a mangled name could never be found again.
                if (! mb_check_encoding($name, 'UTF-8')) {
                    $errors[] = 'Skipped a name that is not valid UTF-8 below "' . $prefix . '".';

                    continue;
                }

                $real = $path;

                if (is_link($path)) {
                    $real = realpath($path);

                    if ($real === false) {
                        // Perhaps a disk that is not mounted: whatever was there is not "gone".
                        $unknown[] = $relative;
                        $errors[]  = 'Broken symbolic link: ' . $relative;

                        continue;
                    }

                    if (! MediaRoots::isInside($real, $folder->rootPath)) {
                        $errors[] = 'Symbolic link leaves the media root: ' . $relative;

                        continue;
                    }
                }

                if (is_dir($real)) {
                    // A link back to a parent directory would never end.
                    if ($this->rules->ignoresFolder($relative) || in_array($real, $ancestors, true)) {
                        continue;
                    }

                    $inside = count($ancestors) <= self::MAX_DEPTH ? $this->list($real) : null;

                    if ($inside === null) {
                        $unknown[] = $relative;
                        $errors[]  = 'Folder could not be listed: ' . $relative;

                        continue;
                    }

                    $stack[] = [$real, $relative . '/', $inside, [...$ancestors, $real]];

                    continue;
                }

                // Listed a moment ago and now gone: perhaps the disk with it (LIB-05).
                if (! file_exists($real)) {
                    $unknown[] = $relative;
                    $errors[]  = 'Disappeared while being listed: ' . $relative;

                    continue;
                }

                $isNfo = strtolower(substr($name, -4)) === '.nfo';

                if (! $isNfo && ! VideoFiles::isVideo($name)) {
                    continue;
                }

                $stat = is_file($real) ? @stat($real) : false;

                if ($stat === false) {
                    $unknown[] = $relative;
                    $errors[]  = 'File could not be examined: ' . $relative;

                    continue;
                }

                if ($isNfo) {
                    if (! $this->rules->ignoresFile($relative, $stat['size'])) {
                        $nfos[$relative] = new FoundFile($relative, $stat['size'], $stat['mtime']);
                    }
                } elseif (! $this->rules->ignoresFile($relative, $stat['size'])) {
                    $files[$relative] = new FoundFile($relative, $stat['size'], $stat['mtime']);
                }
            }
        }

        ksort($files, SORT_STRING);

        ksort($nfos, SORT_STRING);

        return new WalkResult($files, $unknown, $errors, $nfos);
    }

    /**
     * @return list<string>|null
     */
    private function list(string $directory): ?array
    {
        if (! is_dir($directory) || ! is_readable($directory)) {
            return null;
        }

        $entries = @scandir($directory);

        return $entries === false ? null : array_values(array_diff($entries, ['.', '..']));
    }
}
