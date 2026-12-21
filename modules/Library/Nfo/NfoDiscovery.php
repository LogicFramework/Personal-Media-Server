<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

use Closure;
use Modules\Library\Repositories\NfoRepository;
use Modules\Library\Scan\FoundFile;
use Modules\Library\Scan\ScanSummary;
use Modules\Library\Scan\WalkResult;

/**
 * Finds the NFO file of every present video during a scan, reads those that are
 * new or changed, and hands videos whose NFO changed back to the catalog (REC-08).
 *
 * For a video "dir/name.ext": "dir/name.nfo", else "dir/movie.nfo"; and the
 * "tvshow.nfo" of its folder or the nearest one above it, within the library
 * folder. Only reads: nothing is ever written near media (rule 1).
 */
class NfoDiscovery
{
    public function __construct(
        private readonly NfoRepository $nfo,
        private readonly NfoParser $parser = new NfoParser(),
        private readonly bool $enabled = true,
    ) {
    }

    /**
     * @param array<int, array{int, FoundFile}> $present by media file id: folder id and file
     * @param array<int, string>                $paths   by folder id: the absolute path of each folder walked
     * @param array<int, WalkResult>            $walks   by folder id
     * @param Closure(): void                   $alive
     *
     * @return list<int> the files handed back to the catalog
     */
    public function discover(int $libraryId, array $present, array $paths, array $walks, Closure $alive, ScanSummary $summary): array
    {
        $stored = $this->nfo->ofLibrary($libraryId);
        $wanted = []; // Folder id => relative path => true, the NFO files some video uses.
        $uses   = []; // Media file id => [own, show] relative paths.
        $indexes = [];

        foreach ($present as $id => [$folderId, $file]) {
            if (! $this->enabled || ! isset($paths[$folderId])) {
                continue;
            }

            $found     = $indexes[$folderId] ??= $this->index($walks[$folderId]);
            $uses[$id] = [$this->own($file->relativePath, $found), $this->show($file->relativePath, $found)];

            foreach ($uses[$id] as $path) {
                if ($path !== null) {
                    $wanted[$folderId][$path] = true;
                }
            }
        }

        $ids     = []; // Folder id => relative path => media_nfo id.
        $changed = []; // media_nfo id => true, read again in this scan.
        $gone    = [];

        foreach ($stored as $folderId => $rows) {
            foreach ($rows as $path => $row) {
                $path = (string) $path;

                // A folder not walked, or a part of it that could not be examined, keeps what it had (LIB-05).
                if (! isset($paths[$folderId]) || $walks[$folderId]->isUnknown($path)) {
                    $ids[$folderId][$path] = $row['id'];
                } elseif (! isset($wanted[$folderId][$path])) {
                    $gone[] = $row['id'];
                }
            }
        }

        foreach ($wanted as $folderId => $files) {
            foreach (array_keys($files) as $path) {
                $path  = (string) $path;
                $file  = $walks[$folderId]->nfos[$path];
                $known = $stored[$folderId][$path] ?? null;

                if ($known !== null && $known['size'] === $file->size && $known['modified'] === $file->modifiedAt) {
                    $ids[$folderId][$path] = $known['id'];

                    continue;
                }

                $alive();
                $read = $this->read($paths[$folderId] . '/' . $path, $path, $summary);

                if ($read === null) {
                    // Could not be opened now: what was read before stays, and so do the links.
                    if ($known !== null) {
                        $ids[$folderId][$path] = $known['id'];
                    }

                    continue;
                }

                $id                    = $this->nfo->transaction(fn (): int => $this->nfo->store($folderId, $file, ...$read));
                $ids[$folderId][$path] = $id;
                $changed[$id]          = true;
            }
        }

        return $this->nfo->transaction(function () use ($present, $uses, $ids, $changed, $gone): array {
            // Before the files go: a video whose NFO is deleted has to change too.
            $links = $this->nfo->links(array_keys($present));
            $this->nfo->delete($gone);
            $affect = [];

            foreach ($present as $id => [$folderId]) {
                // A file of a folder that was not walked keeps its links. Turned off, every link goes.
                if ($this->enabled && ! isset($uses[$id])) {
                    continue;
                }

                [$own, $show] = $uses[$id] ?? [null, null];
                $before       = $links[$id] ?? [null, null];
                $link         = [
                    $own === null ? null : ($ids[$folderId][$own] ?? null),
                    $show === null ? null : ($ids[$folderId][$show] ?? null),
                ];

                if ($link !== $before) {
                    $this->nfo->link($id, ...$link);
                    $affect[] = $id;
                } elseif (isset($changed[$link[0] ?? 0]) || isset($changed[$link[1] ?? 0])) {
                    $affect[] = $id;
                }
            }

            return $this->nfo->handBack($affect);
        });
    }

    /**
     * @return array<string, string> relative path by its lower case, of the NFO files walked
     */
    private function index(WalkResult $walk): array
    {
        $index = [];

        foreach (array_keys($walk->nfos) as $path) {
            $index[mb_strtolower((string) $path)] ??= (string) $path;
        }

        return $index;
    }

    /**
     * @param array<string, string> $found
     */
    private function own(string $video, array $found): ?string
    {
        $slash = strrpos($video, '/');
        $dir   = $slash === false ? '' : substr($video, 0, $slash + 1);
        $name  = substr($video, strlen($dir));
        $dot   = strrpos($name, '.');
        $stem  = $dot === false ? $name : substr($name, 0, $dot);

        return $found[mb_strtolower($dir . $stem . '.nfo')] ?? $found[mb_strtolower($dir . 'movie.nfo')] ?? null;
    }

    /**
     * @param array<string, string> $found
     */
    private function show(string $video, array $found): ?string
    {
        $dir = $video;

        while (($slash = strrpos($dir, '/')) !== false) {
            $dir = substr($dir, 0, $slash);

            if (isset($found[mb_strtolower($dir . '/tvshow.nfo')])) {
                return $found[mb_strtolower($dir . '/tvshow.nfo')];
            }
        }

        return $found['tvshow.nfo'] ?? null;
    }

    /**
     * @return array{?NfoInfo, ?string}|null what was read, or why it cannot be used; null when the
     *                                       file could not be opened
     */
    private function read(string $path, string $relativePath, ScanSummary $summary): ?array
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? @filesize($path) : false;

        if ($size !== false && $size > NfoParser::MAX_BYTES) {
            return [null, NfoException::TOO_LARGE];
        }

        $content = $size === false ? false : @file_get_contents($path, false, null, 0, NfoParser::MAX_BYTES + 1);

        if ($content === false) {
            $summary->error('NFO file could not be read: ' . $relativePath);

            return null;
        }

        try {
            return [$this->parser->parse($content), null];
        } catch (NfoException $e) {
            return [null, $e->reason];
        }
    }
}
