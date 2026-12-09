<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

use Modules\Admin\Health\Checks\DirectoriesCheck;
use Modules\Library\Support\MediaRoots;

/**
 * What `pms:doctor --fix` does: creates the directories PMS writes to when they are
 * missing, and nothing else. It never creates one inside a media root, never changes
 * the permissions of what exists, and never touches a file.
 */
final class DirectoryFixer
{
    /**
     * @param list<string> $mediaPaths configured media root paths
     */
    public function __construct(
        private readonly string $writablePath,
        private readonly string $cachePath,
        private readonly array $mediaPaths,
    ) {
    }

    /**
     * @return list<array{path: string, created: bool}> one entry for each directory that was missing
     */
    public function fix(): array
    {
        $paths = [];

        foreach (DirectoriesCheck::WRITABLE_SUBDIRECTORIES as $directory) {
            $paths[] = rtrim($this->writablePath, '/\\') . '/' . $directory;
        }

        if ($this->cachePath !== '') {
            $paths[] = $this->cachePath;
        }

        $done = [];

        foreach ($paths as $path) {
            clearstatcache(true, $path);

            if (@is_dir($path)) {
                continue;
            }

            $done[] = ['path' => $path, 'created' => $this->isOutsideMedia($path) && @mkdir($path, 0775, true)];
        }

        return $done;
    }

    /** Judged by the nearest directory that exists, because the path itself does not yet. */
    private function isOutsideMedia(string $path): bool
    {
        $existing = $path;

        while ($existing !== '' && ! @is_dir($existing)) {
            $parent = dirname($existing);

            if ($parent === $existing) {
                return false;
            }

            $existing = $parent;
        }

        $real = @realpath($existing);

        if ($real === false) {
            return false;
        }

        foreach ($this->mediaPaths as $media) {
            if (MediaRoots::isInside($real, @realpath($media) ?: $media)) {
                return false;
            }
        }

        return true;
    }
}
