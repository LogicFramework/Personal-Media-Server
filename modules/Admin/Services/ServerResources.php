<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use FilesystemIterator;
use Modules\Playback\Services\Hls\HlsCache;
use Modules\Playback\Services\Sessions\StreamMonitor;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Room and sizes on the server, for the administrator. It only reads, except for clearing the
 * temporary streaming files of sessions that ended; no path below a media root is ever written.
 */
final class ServerResources
{
    /** Below this share of free space a disk is called low. */
    public const LOW_PERCENT = 10.0;
    /** And below this many bytes, whatever the share. */
    public const LOW_BYTES = 5_368_709_120;

    /**
     * @param array<string, string> $disks  label => path, for example the media folders and the data folder
     * @param array<string, string> $sizes  label => file or folder whose size is shown
     */
    public function __construct(
        private readonly array $disks,
        private readonly array $sizes,
        private readonly ?HlsCache $hls,
        private readonly ?StreamMonitor $streams,
    ) {
    }

    /**
     * @return list<array{label: string, path: string, free: int, total: int, percent: float, low: bool}>
     *         One entry per distinct disk (two folders on the same disk are shown once, with the first label).
     */
    public function disks(): array
    {
        $found = [];
        $seen  = [];

        foreach ($this->disks as $label => $path) {
            $free  = $path === '' ? false : @disk_free_space($path);
            $total = $path === '' ? false : @disk_total_space($path);

            if ($free === false || $total === false || $total <= 0) {
                continue;
            }

            $key = (int) $total . ':' . (int) $free;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $percent    = round($free / $total * 100, 1);
            $found[]    = [
                'label'   => (string) $label,
                'path'    => $path,
                'free'    => (int) $free,
                'total'   => (int) $total,
                'percent' => $percent,
                'low'     => $percent < self::LOW_PERCENT || $free < self::LOW_BYTES,
            ];
        }

        return $found;
    }

    public function hasLowDisk(): bool
    {
        foreach ($this->disks() as $disk) {
            if ($disk['low']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> label => bytes, for the folders and files that PMS itself fills */
    public function sizes(): array
    {
        $sizes = [];

        foreach ($this->sizes as $label => $path) {
            $sizes[$label] = self::bytes($path);
        }

        if ($this->hls !== null) {
            $sizes['hls'] = $this->hls->bytes();
        }

        return $sizes;
    }

    /**
     * Removes the temporary streaming files (HLS segments) of sessions that are not playing any more.
     * Artwork and subtitles are kept: they would have to be downloaded or converted again.
     *
     * @return array{removed: int, bytes: int}
     */
    public function clearFinishedStreams(): array
    {
        if ($this->hls === null || $this->streams === null) {
            return ['removed' => 0, 'bytes' => 0];
        }

        $active  = array_flip(array_map(static fn (array $s): string => (string) $s['id'], $this->streams->active()));
        $removed = 0;
        $bytes   = 0;

        foreach ($this->hls->sessionIds() as $id) {
            if (isset($active[$id])) {
                continue;
            }

            $bytes += $this->hls->sessionBytes($id);
            $this->hls->delete($id);
            $removed++;
        }

        return ['removed' => $removed, 'bytes' => $bytes];
    }

    public static function bytes(string $path): int
    {
        if ($path === '' || ! file_exists($path)) {
            return 0;
        }

        if (is_file($path)) {
            return (int) @filesize($path);
        }

        $total = 0;

        try {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile() && ! $file->isLink()) {
                    $total += (int) $file->getSize();
                }
            }
        } catch (Throwable) {
            // A folder that cannot be read counts what could be read.
        }

        return $total;
    }
}
