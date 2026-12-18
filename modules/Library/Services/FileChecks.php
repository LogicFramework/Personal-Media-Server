<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use CodeIgniter\Database\BaseConnection;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Support\MediaRoots;

/**
 * Decodes a few seconds at the start, middle and end of each file and records whether that went
 * cleanly, so that files that will not play well are found before someone presses play. FFmpeg only
 * reads the file: nothing is written below a media root. Checking runs in the CLI worker only.
 */
class FileChecks
{
    /** Files checked by one run of the job. */
    public const BATCH = 6;

    /** Seconds decoded at each point. */
    private const SAMPLE = 8;

    /** Lines of decoder errors tolerated at one point; a damaged frame now and then plays fine. */
    private const TOLERATED = 3;

    public const PROBLEMS = ['unreachable', 'no_video', 'no_audio', 'no_duration', 'decode_errors', 'timeout'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProcessRunner $runner,
        private readonly MediaRoots $roots,
        private readonly string $ffmpegPath,
        private readonly float $timeoutSeconds = 90.0,
    ) {
    }

    /**
     * Present files never checked or changed since, oldest first.
     *
     * @return list<array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int|null}>
     */
    public function due(int $limit): array
    {
        $rows = $this->db->query(
            "SELECT m.id, fo.root_key, fo.relative_path AS folder, m.relative_path, m.size_bytes, m.modified_at, m.duration_ms
             FROM {$this->t('media_files')} AS m
             JOIN {$this->t('library_folders')} AS fo ON fo.id = m.library_folder_id
             LEFT JOIN {$this->t('media_file_checks')} AS c ON c.media_file_id = m.id
             WHERE m.status = 'present' AND m.probed_at IS NOT NULL
               AND (c.media_file_id IS NULL OR c.size_bytes <> m.size_bytes OR COALESCE(c.modified_at, '') <> COALESCE(m.modified_at, ''))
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
            'duration_ms' => $r['duration_ms'] === null ? null : (int) $r['duration_ms'],
        ], $rows);
    }

    /**
     * Checks one file from due() and records the result.
     *
     * @param array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int|null} $file
     *
     * @return list<string> the problems found
     */
    public function check(array $file, ?callable $tick = null): array
    {
        [$problems, $detail] = $this->inspect($file, $tick);

        $this->db->query(
            "INSERT OR REPLACE INTO {$this->t('media_file_checks')} (media_file_id, size_bytes, modified_at, status, problems, detail, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$file['id'], $file['size'], $file['modified_at'], $problems === [] ? 'ok' : 'problem', implode(',', $problems), $detail === '' ? null : mb_substr($detail, 0, 1000), gmdate('Y-m-d H:i:s')],
        );

        return $problems;
    }

    /** Checks the next files that are due; the number checked. */
    public function runBatch(?callable $tick = null): int
    {
        $files = $this->due(self::BATCH);

        foreach ($files as $file) {
            $this->check($file, $tick);
        }

        return count($files);
    }

    /**
     * @return array{present: int, checked: int, problems: int}
     */
    public function counts(): array
    {
        $row = $this->db->query(
            "SELECT count(*) AS present,
                    sum(CASE WHEN c.media_file_id IS NOT NULL THEN 1 ELSE 0 END) AS checked,
                    sum(CASE WHEN c.status = 'problem' THEN 1 ELSE 0 END) AS problems
             FROM {$this->t('media_files')} AS m
             LEFT JOIN {$this->t('media_file_checks')} AS c ON c.media_file_id = m.id
             WHERE m.status = 'present'",
        )->getRowArray() ?? [];

        return ['present' => (int) ($row['present'] ?? 0), 'checked' => (int) ($row['checked'] ?? 0), 'problems' => (int) ($row['problems'] ?? 0)];
    }

    /**
     * Present files whose last check found a problem.
     *
     * @return list<array{id: int, file: string, problems: list<string>, detail: string, checkedAt: string}>
     */
    public function problems(int $limit = 100): array
    {
        $rows = $this->db->query(
            "SELECT m.id, fo.root_key, m.relative_path, c.problems, c.detail, c.checked_at
             FROM {$this->t('media_file_checks')} AS c
             JOIN {$this->t('media_files')} AS m ON m.id = c.media_file_id AND m.status = 'present'
             JOIN {$this->t('library_folders')} AS fo ON fo.id = m.library_folder_id
             WHERE c.status = 'problem'
             ORDER BY fo.root_key, m.relative_path
             LIMIT ?",
            [$limit],
        )->getResultArray();

        return array_map(static fn (array $r): array => [
            'id'        => (int) $r['id'],
            'file'      => $r['root_key'] . ':' . $r['relative_path'],
            'problems'  => array_values(array_filter(explode(',', (string) $r['problems']))),
            'detail'    => (string) ($r['detail'] ?? ''),
            'checkedAt' => (string) $r['checked_at'],
        ], $rows);
    }

    /**
     * @param array{id: int, root_key: string, path: string, size: int, modified_at: string|null, duration_ms: int|null} $file
     *
     * @return array{list<string>, string}
     */
    private function inspect(array $file, ?callable $tick): array
    {
        $path = $this->roots->configuredPath($file['root_key'], $file['path']);

        if ($path === null || ! is_file($path)) {
            return [['unreachable'], ''];
        }

        $kinds    = array_column($this->db->query("SELECT DISTINCT kind FROM {$this->t('media_streams')} WHERE media_file_id = ?", [$file['id']])->getResultArray(), 'kind');
        $problems = [];

        if (! in_array('video', $kinds, true)) {
            $problems[] = 'no_video';
        }

        if (! in_array('audio', $kinds, true)) {
            $problems[] = 'no_audio';
        }

        $seconds = $file['duration_ms'] === null ? 0 : intdiv($file['duration_ms'], 1000);

        if ($seconds <= 0) {
            $problems[] = 'no_duration';
        }

        // Start, middle and end; a short or unknown length is read from the start only.
        $points = $seconds > 3 * self::SAMPLE ? [0, intdiv($seconds, 2), max(0, $seconds - 2 * self::SAMPLE)] : [0];
        $errors = [];

        foreach ($points as $point) {
            if ($tick !== null) {
                $tick();
            }

            try {
                $result = $this->runner->run([
                    $this->ffmpegPath, '-hide_banner', '-nostdin', '-v', 'error', '-threads', '1',
                    '-ss', (string) $point, '-i', $path, '-t', (string) self::SAMPLE,
                    '-map', '0:v:0?', '-map', '0:a:0?', '-f', 'null', '-',
                ], timeoutSeconds: $this->timeoutSeconds, maxOutputBytes: 262_144);
            } catch (ProcessException $e) {
                $errors[] = $e->getMessage();
                $problems[] = 'decode_errors';

                break;
            }

            if ($result->timedOut) {
                $problems[] = 'timeout';

                break;
            }

            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $result->stderr))));

            if ($result->exitCode !== 0 || count($lines) > self::TOLERATED) {
                $problems[] = 'decode_errors';
                $errors[]   = gmdate('H:i:s', $point) . ': ' . implode(' | ', array_slice($lines, 0, 3));

                break;
            }
        }

        return [array_values(array_unique($problems)), implode("\n", $errors)];
    }

    private function t(string $name): string
    {
        return $this->db->prefixTable($name);
    }
}
