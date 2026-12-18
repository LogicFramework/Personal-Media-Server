<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Thumbnails;

use CodeIgniter\Database\BaseConnection;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Support\MediaRoots;

/**
 * Small frames of each file, a few sheets of them, shown above the seek bar while someone looks
 * for a place. FFmpeg decodes only the key frames, which is quick, and only reads the file: the
 * sheets are written below the cache directory, never below a media root. Made in the CLI worker
 * only. A file whose frames could not be taken is not tried again until it changes.
 *
 * It lives beside the stream caches: the Library module writes nothing at all (rule 1).
 */
class MediaThumbnails
{
    /** Files done by one run of the job. */
    public const BATCH = 4;

    /** One frame every this many milliseconds. */
    public const INTERVAL_MS = 10_000;

    /** Width of one frame in pixels; the height follows the picture. */
    public const WIDTH = 160;

    /** Frames per sheet: COLUMNS across, ROWS down. */
    public const COLUMNS = 10;

    public const ROWS = 10;

    /** The folder below the cache directory. */
    public const FOLDER = 'thumbnails';

    private const SHEET = '/^sheet-(\d{3})\.jpg$/D';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProcessRunner $runner,
        private readonly MediaRoots $roots,
        private readonly string $ffmpegPath,
        private readonly string $cachePath,
        private readonly float $timeoutSeconds = 1800.0,
    ) {
    }

    /**
     * Present files with a video stream and a length that have no sheets yet, or changed since.
     *
     * @return list<array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int}>
     */
    public function due(int $limit): array
    {
        $rows = $this->db->query(
            "SELECT m.id, fo.root_key, fo.relative_path AS folder, m.relative_path, m.size_bytes, m.modified_at, m.duration_ms
             FROM {$this->t('media_files')} AS m
             JOIN {$this->t('library_folders')} AS fo ON fo.id = m.library_folder_id
             LEFT JOIN {$this->t('media_thumbnails')} AS t ON t.media_file_id = m.id
             WHERE m.status = 'present' AND m.probed_at IS NOT NULL AND m.duration_ms > 0
               AND EXISTS (SELECT 1 FROM {$this->t('media_streams')} AS s WHERE s.media_file_id = m.id AND s.kind = 'video')
               AND (t.media_file_id IS NULL OR t.size_bytes <> m.size_bytes OR COALESCE(t.modified_at, '') <> COALESCE(m.modified_at, ''))
             ORDER BY m.id
             LIMIT ?",
            [$limit],
        )->getResultArray();

        return array_map(static fn (array $r): array => [
            'id'          => (int) $r['id'],
            'root_key'    => (string) $r['root_key'],
            'path'        => ltrim(trim((string) $r['folder'], '/') . '/' . $r['relative_path'], '/'),
            'size'        => (int) $r['size_bytes'],
            'modified_at' => $r['modified_at'] === null ? null : (string) $r['modified_at'],
            'duration_ms' => (int) $r['duration_ms'],
        ], $rows);
    }

    /** Clears what is stale, then makes the sheets of the next files; the number of files done. */
    public function runBatch(?callable $tick = null): int
    {
        if ($this->base() === null) {
            return 0;
        }

        $this->sweep();
        $files = $this->due(self::BATCH);

        foreach ($files as $file) {
            $this->make($file, $tick);
        }

        return count($files);
    }

    /**
     * Makes the sheets of one file from due() and records the result. Whatever there was of an
     * earlier version of the file goes.
     *
     * @param array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int} $file
     *
     * @return bool whether sheets were made
     */
    public function make(array $file, ?callable $tick = null): bool
    {
        $base = $this->base();

        if ($base === null) {
            return false;
        }

        $old = $this->row($file['id']);

        if ($old !== null && $old['directory'] !== null) {
            $this->remove($old['directory']);
        }

        $tick !== null && $tick();
        [$directory, $failure] = $this->frames($file, $base);

        if ($directory === null) {
            $this->record($file, ['status' => 'failed', 'detail' => mb_substr($failure, 0, 1000)]);

            return false;
        }

        $sheets = count(glob($base . '/' . $directory . '/sheet-*.jpg') ?: []);
        $size   = @getimagesize($base . '/' . $directory . '/sheet-001.jpg');

        if ($sheets === 0 || $size === false) {
            $this->remove($directory);
            $this->record($file, ['status' => 'failed', 'detail' => 'FFmpeg made no usable picture.']);

            return false;
        }

        $this->record($file, [
            'status'      => 'ready',
            'directory'   => $directory,
            'interval_ms' => self::INTERVAL_MS,
            'tile_width'  => intdiv($size[0], self::COLUMNS),
            'tile_height' => intdiv($size[1], self::ROWS),
            'columns'     => self::COLUMNS,
            'rows'        => self::ROWS,
            'sheets'      => $sheets,
            // The last sheet is filled up with black: only these frames show the file.
            'count'       => min($sheets * self::COLUMNS * self::ROWS, intdiv($file['duration_ms'] - 1, self::INTERVAL_MS) + 1),
        ]);

        return true;
    }

    /**
     * How the player reads the sheets of a file, or null while it has none.
     *
     * @return array{interval_ms: int, width: int, height: int, columns: int, rows: int, count: int, sheets: int}|null
     */
    public function of(int $mediaFileId): ?array
    {
        $row = $this->row($mediaFileId);

        if ($row === null || $row['status'] !== 'ready') {
            return null;
        }

        return [
            'interval_ms' => (int) $row['interval_ms'],
            'width'       => (int) $row['tile_width'],
            'height'      => (int) $row['tile_height'],
            'columns'     => (int) $row['columns'],
            'rows'        => (int) $row['rows'],
            'count'       => (int) $row['count'],
            'sheets'      => (int) $row['sheets'],
        ];
    }

    /**
     * Where Nginx finds one sheet of a file, or null. A sheet that is gone (the cache was emptied)
     * puts the file back in line.
     */
    public function sheetUri(int $mediaFileId, string $name): ?string
    {
        $row = preg_match(self::SHEET, $name, $match) === 1 ? $this->row($mediaFileId) : null;

        if ($row === null || $row['status'] !== 'ready' || (int) $match[1] < 1 || (int) $match[1] > (int) $row['sheets']) {
            return null;
        }

        $base = $this->base();

        if ($base === null || ! is_file($base . '/' . $row['directory'] . '/' . $name)) {
            $this->forget($mediaFileId);

            return null;
        }

        return '/_cache/' . $row['directory'] . '/' . $name;
    }

    /**
     * @return array{files: int, ready: int, failed: int}
     */
    public function counts(): array
    {
        $row = $this->db->query(
            "SELECT count(*) AS files,
                    sum(CASE WHEN t.status = 'ready' THEN 1 ELSE 0 END) AS ready,
                    sum(CASE WHEN t.status = 'failed' THEN 1 ELSE 0 END) AS failed
             FROM {$this->t('media_files')} AS m
             LEFT JOIN {$this->t('media_thumbnails')} AS t ON t.media_file_id = m.id
             WHERE m.status = 'present'",
        )->getRowArray() ?? [];

        return ['files' => (int) ($row['files'] ?? 0), 'ready' => (int) ($row['ready'] ?? 0), 'failed' => (int) ($row['failed'] ?? 0)];
    }

    /**
     * Drops what nothing should show any more: the sheets of files that are missing, sheets whose
     * folder is gone (they are made again), and folders no row refers to (a deleted file).
     */
    public function sweep(): void
    {
        $base = $this->base();

        if ($base === null) {
            return;
        }

        $kept = [];

        foreach (
            $this->db->query(
                "SELECT t.media_file_id, t.directory, t.status, m.status AS file_status
             FROM {$this->t('media_thumbnails')} AS t JOIN {$this->t('media_files')} AS m ON m.id = t.media_file_id",
            )->getResultArray() as $row
        ) {
            $directory = $row['directory'] === null ? null : (string) $row['directory'];

            if ($row['file_status'] !== 'present' || ($row['status'] === 'ready' && ($directory === null || ! is_dir($base . '/' . $directory)))) {
                $this->forget((int) $row['media_file_id']);

                continue;
            }

            if ($directory !== null) {
                $kept[$directory] = true;
            }
        }

        foreach (glob($base . '/' . self::FOLDER . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $name = self::FOLDER . '/' . basename($folder);

            // Only folders this class names; one being written is younger than an hour.
            if (
                ! isset($kept[$name]) && preg_match('#^' . self::FOLDER . '/(?:\d+-[0-9a-f]{12}|\.part-[0-9a-f]{12})$#D', $name) === 1
                && (int) @filemtime($folder) < time() - 3600
            ) {
                $this->remove($name);
            }
        }
    }

    /** Forgets the sheets of a file and deletes them; they are made again if it is present. */
    public function forget(int $mediaFileId): void
    {
        $row = $this->row($mediaFileId);

        if ($row === null) {
            return;
        }

        if ($row['directory'] !== null) {
            $this->remove((string) $row['directory']);
        }

        $this->db->query("DELETE FROM {$this->t('media_thumbnails')} WHERE media_file_id = ?", [$mediaFileId]);
    }

    /**
     * Runs FFmpeg into a folder of its own, then moves the folder into place, so that a reader never
     * sees half of it.
     *
     * @param array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int} $file
     *
     * @return array{string|null, string} the folder below the cache directory, or null and why not
     */
    private function frames(array $file, string $base): array
    {
        $path = $this->roots->configuredPath($file['root_key'], $file['path']);

        if ($path === null || ! is_file($path)) {
            return [null, 'The file cannot be read.'];
        }

        $directory = self::FOLDER . '/' . $file['id'] . '-' . substr(hash('sha256', $file['size'] . '|' . ($file['modified_at'] ?? '')), 0, 12);
        $partial   = self::FOLDER . '/.part-' . bin2hex(random_bytes(6));

        if (! is_dir($base . '/' . self::FOLDER) && ! @mkdir($base . '/' . self::FOLDER, 0775, true) && ! is_dir($base . '/' . self::FOLDER)) {
            return [null, 'The thumbnail folder cannot be created.'];
        }

        if (! @mkdir($base . '/' . $partial, 0775)) {
            return [null, 'The thumbnail folder cannot be created.'];
        }

        try {
            $result = $this->runner->run([
                $this->ffmpegPath, '-hide_banner', '-nostdin', '-v', 'error', '-threads', '1',
                // Key frames only: a few seconds instead of decoding the whole film.
                '-skip_frame', 'nokey', '-i', $path, '-map', '0:v:0', '-an', '-sn', '-dn',
                // Square pixels first, so that a film stored squeezed is shown as it is seen.
                '-vf', 'fps=1/' . intdiv(self::INTERVAL_MS, 1000) . ',scale=iw*sar:ih,scale=' . self::WIDTH . ':-2,setsar=1,tile=' . self::COLUMNS . 'x' . self::ROWS,
                '-q:v', '5', '-f', 'image2', $base . '/' . $partial . '/sheet-%03d.jpg',
            ], timeoutSeconds: $this->timeoutSeconds, maxOutputBytes: 65_536);
        } catch (ProcessException $e) {
            $this->remove($partial);

            return [null, $e->getMessage()];
        }

        if ($result->timedOut || $result->exitCode !== 0) {
            $this->remove($partial);
            $lines = array_slice(array_values(array_filter(array_map(trim(...), explode("\n", $result->stderr)))), 0, 3);

            return [null, $result->timedOut ? 'FFmpeg took too long.' : 'FFmpeg failed: ' . implode(' | ', $lines)];
        }

        $this->remove($directory);

        if (! @rename($base . '/' . $partial, $base . '/' . $directory)) {
            $this->remove($partial);

            return [null, 'The thumbnails cannot be moved into place.'];
        }

        return [$directory, ''];
    }

    /**
     * @param array{id: int, size: int, modified_at: string|null} $file
     * @param array<string, int|string|null>                     $values
     */
    private function record(array $file, array $values): void
    {
        $columns = ['directory', 'interval_ms', 'tile_width', 'tile_height', 'columns', 'rows', 'sheets', 'count', 'detail'];
        $row     = ['media_file_id' => $file['id'], 'size_bytes' => $file['size'], 'modified_at' => $file['modified_at'], 'status' => $values['status']]
            + array_fill_keys($columns, null);

        foreach ($columns as $column) {
            $row[$column] = $values[$column] ?? null;
        }

        $row['made_at'] = gmdate('Y-m-d H:i:s');

        $this->db->query(
            "INSERT OR REPLACE INTO {$this->t('media_thumbnails')} (" . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
            array_values($row),
        );
    }

    /**
     * @return array{status: string, directory: string|null, interval_ms: int|string|null, tile_width: int|string|null, tile_height: int|string|null, columns: int|string|null, rows: int|string|null, sheets: int|string|null, count: int|string|null}|null
     */
    private function row(int $mediaFileId): ?array
    {
        /** @var array{status: string, directory: string|null, interval_ms: int|string|null, tile_width: int|string|null, tile_height: int|string|null, columns: int|string|null, rows: int|string|null, sheets: int|string|null, count: int|string|null}|null $row */
        $row = $this->db->query("SELECT * FROM {$this->t('media_thumbnails')} WHERE media_file_id = ?", [$mediaFileId])->getRowArray();

        return $row;
    }

    /** Deletes a folder this class made, below the cache directory only. */
    private function remove(string $directory): void
    {
        $base = $this->base();

        if ($base === null || preg_match('#^' . self::FOLDER . '/[A-Za-z0-9.-]+$#D', $directory) !== 1 || ! is_dir($base . '/' . $directory)) {
            return;
        }

        foreach (glob($base . '/' . $directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($base . '/' . $directory);
    }

    private function base(): ?string
    {
        $base = rtrim($this->cachePath, '/');

        return $base === '' || ! is_dir($base) ? null : $base;
    }

    private function t(string $name): string
    {
        return $this->db->prefixTable($name);
    }
}
