<?php

declare(strict_types=1);

namespace Modules\Library\Markers;

use CodeIgniter\Database\BaseConnection;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Support\MediaRoots;

/**
 * Finds the intro and the credits of episodes: the stretch of sound an episode shares with other
 * episodes of its season near its start, and near its end. The worker takes an audio fingerprint of
 * the first minutes and the last five of each episode with FFmpeg, which only reads the file; the
 * comparison is arithmetic. The player offers to skip what was found.
 */
class MediaMarkers
{
    /** Files fingerprinted by one run of the job. */
    public const BATCH = 4;

    /** At most this much of the start is listened to, and a quarter of a short episode. */
    private const HEAD_SECONDS = 600;

    private const TAIL_SECONDS = 300;

    /** An intro or credits shorter than this is a coincidence; longer is a scene repeated. */
    private const MIN_SECONDS = 15;

    private const MAX_INTRO_SECONDS = 180;

    /** Episodes of the season compared with each one, the nearest numbers first. */
    private const SIBLINGS = 3;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProcessRunner $runner,
        private readonly MediaRoots $roots,
        private readonly string $ffmpegPath,
        private readonly SegmentMatcher $matcher = new SegmentMatcher(),
    ) {
    }

    /**
     * What to offer to skip in a file.
     *
     * @return array{intro: array{start_ms: int, end_ms: int}|null, credits: array{start_ms: int, end_ms: int}|null}
     */
    public function of(int $fileId): array
    {
        $found = ['intro' => null, 'credits' => null];

        foreach ($this->db->query("SELECT kind, start_ms, end_ms FROM {$this->t('media_markers')} WHERE media_file_id = ?", [$fileId])->getResultArray() as $row) {
            $found[$row['kind']] = ['start_ms' => (int) $row['start_ms'], 'end_ms' => (int) $row['end_ms']];
        }

        return $found;
    }

    /** Fingerprints the next files and compares those that can be; the number fingerprinted. */
    public function runBatch(?callable $tick = null): int
    {
        $files = $this->due(self::BATCH);

        foreach ($files as $file) {
            if ($tick !== null) {
                $tick();
            }

            $this->fingerprint($file);
        }

        foreach ($this->unanalyzed() as $fileId) {
            if ($tick !== null) {
                $tick();
            }

            $this->analyze($fileId);
        }

        return count($files);
    }

    /**
     * Present episode files with sound, never fingerprinted or changed since, of seasons with
     * another present episode file.
     *
     * @return list<array{id: int, path: string|null, size: int, modified_at: string|null, duration_ms: int}>
     */
    public function due(int $limit): array
    {
        $rows = $this->db->query(
            "SELECT m.id, fo.root_key, fo.relative_path AS folder, m.relative_path, m.size_bytes, m.modified_at, m.duration_ms
             FROM {$this->t('media_files')} AS m
             JOIN {$this->t('library_folders')} AS fo ON fo.id = m.library_folder_id
             LEFT JOIN {$this->t('audio_fingerprints')} AS a ON a.media_file_id = m.id
             WHERE m.status = 'present' AND m.duration_ms > 0
               AND (a.media_file_id IS NULL OR a.size_bytes <> m.size_bytes OR COALESCE(a.modified_at, '') <> COALESCE(m.modified_at, ''))
               AND EXISTS (SELECT 1 FROM {$this->t('media_streams')} AS s WHERE s.media_file_id = m.id AND s.kind = 'audio')
               AND EXISTS (
                   SELECT 1 FROM {$this->t('title_files')} AS f
                   JOIN {$this->t('titles')} AS ep ON ep.id = f.title_id AND ep.kind = 'episode'
                   JOIN {$this->t('titles')} AS sib ON sib.parent_id = ep.parent_id AND sib.kind = 'episode'
                   JOIN {$this->t('title_files')} AS sf ON sf.title_id = sib.id AND sf.media_file_id <> m.id
                   JOIN {$this->t('media_files')} AS sm ON sm.id = sf.media_file_id AND sm.status = 'present'
                   WHERE f.media_file_id = m.id
               )
             ORDER BY m.id
             LIMIT ?",
            [$limit],
        )->getResultArray();

        return array_map(fn (array $r): array => [
            'id'          => (int) $r['id'],
            'path'        => $this->roots->configuredPath((string) $r['root_key'], ltrim(trim((string) $r['folder'], '/') . '/' . $r['relative_path'], '/')),
            'size'        => (int) $r['size_bytes'],
            'modified_at' => $r['modified_at'] === null ? null : (string) $r['modified_at'],
            'duration_ms' => (int) $r['duration_ms'],
        ], $rows);
    }

    /**
     * @param array{id: int, path: string|null, size: int, modified_at: string|null, duration_ms: int} $file
     */
    public function fingerprint(array $file): bool
    {
        $seconds = intdiv($file['duration_ms'], 1000);
        $head    = min(self::HEAD_SECONDS, max(60, intdiv($seconds, 4)));
        $offset  = max(0, $seconds - self::TAIL_SECONDS);

        if ($file['path'] === null || ! is_file($file['path'])) {
            return false;
        }

        $start = $this->listen($file['path'], 0, $head);
        $end   = $this->listen($file['path'], $offset, self::TAIL_SECONDS);

        if ($start === null || $end === null) {
            return false;
        }

        $this->db->query(
            "INSERT OR REPLACE INTO {$this->t('audio_fingerprints')} (media_file_id, size_bytes, modified_at, head, tail, tail_offset_ms, created_at, analyzed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL)",
            [$file['id'], $file['size'], $file['modified_at'], base64_encode($start), base64_encode($end), $offset * 1000, gmdate('Y-m-d H:i:s')],
        );
        $this->db->query("DELETE FROM {$this->t('media_markers')} WHERE media_file_id = ?", [$file['id']]);

        // Episodes of the season that found nothing so far may find it with this one.
        foreach ($this->siblings($file['id']) as $sibling) {
            $this->db->query(
                "UPDATE {$this->t('audio_fingerprints')} SET analyzed_at = NULL
                 WHERE media_file_id = ? AND (SELECT count(*) FROM {$this->t('media_markers')} WHERE media_file_id = ?) < 2",
                [$sibling, $sibling],
            );
        }

        return true;
    }

    /** Compares one fingerprinted file with its season and records what it found. */
    public function analyze(int $fileId): void
    {
        $mine     = $this->stored($fileId);
        $siblings = array_slice(array_values(array_filter(array_map($this->stored(...), $this->siblings($fileId)))), 0, self::SIBLINGS);

        if ($mine === null || $siblings === []) {
            return;
        }

        $min   = (int) ceil(self::MIN_SECONDS / SegmentMatcher::ITEM_SECONDS);
        $intro = $credits = null;

        foreach ($siblings as $other) {
            $found = $this->matcher->longest($mine['head'], $other['head'], $min);

            if ($found !== null && $found['length'] * SegmentMatcher::ITEM_SECONDS <= self::MAX_INTRO_SECONDS && ($intro === null || $found['length'] > $intro['length'])) {
                $intro = $found;
            }

            $found = $this->matcher->longest($mine['tail'], $other['tail'], $min);

            if ($found !== null && ($credits === null || $found['length'] > $credits['length'])) {
                $credits = $found;
            }
        }

        $ms = static fn (int $items): int => (int) round($items * SegmentMatcher::ITEM_SECONDS * 1000);
        $this->db->query("DELETE FROM {$this->t('media_markers')} WHERE media_file_id = ?", [$fileId]);

        foreach (['intro' => [$intro, 0], 'credits' => [$credits, $mine['tailOffset']]] as $kind => [$found, $offset]) {
            if ($found !== null) {
                $this->db->query(
                    "INSERT INTO {$this->t('media_markers')} (media_file_id, kind, start_ms, end_ms) VALUES (?, ?, ?, ?)",
                    [$fileId, $kind, $offset + $ms($found['a']), $offset + $ms($found['a'] + $found['length'])],
                );
            }
        }

        $this->db->query("UPDATE {$this->t('audio_fingerprints')} SET analyzed_at = ? WHERE media_file_id = ?", [gmdate('Y-m-d H:i:s'), $fileId]);
    }

    /** @return list<int> fingerprinted files not compared since their season changed */
    private function unanalyzed(): array
    {
        return array_map(intval(...), array_column(
            $this->db->query("SELECT media_file_id FROM {$this->t('audio_fingerprints')} WHERE analyzed_at IS NULL ORDER BY media_file_id LIMIT 200")->getResultArray(),
            'media_file_id',
        ));
    }

    /** @return list<int> the other present files of the file's season, the nearest episode numbers first */
    private function siblings(int $fileId): array
    {
        $rows = $this->db->query(
            "SELECT sf.media_file_id, min(abs(sib.episode_number - ep.episode_number)) AS distance
             FROM {$this->t('title_files')} AS f
             JOIN {$this->t('titles')} AS ep ON ep.id = f.title_id AND ep.kind = 'episode'
             JOIN {$this->t('titles')} AS sib ON sib.parent_id = ep.parent_id AND sib.kind = 'episode'
             JOIN {$this->t('title_files')} AS sf ON sf.title_id = sib.id AND sf.media_file_id <> f.media_file_id
             JOIN {$this->t('media_files')} AS sm ON sm.id = sf.media_file_id AND sm.status = 'present'
             WHERE f.media_file_id = ?
             GROUP BY sf.media_file_id
             ORDER BY distance, sf.media_file_id",
            [$fileId],
        )->getResultArray();

        return array_map(static fn (array $r): int => (int) $r['media_file_id'], $rows);
    }

    /** @return array{head: list<int>, tail: list<int>, tailOffset: int}|null */
    private function stored(int $fileId): ?array
    {
        $row = $this->db->query("SELECT head, tail, tail_offset_ms FROM {$this->t('audio_fingerprints')} WHERE media_file_id = ?", [$fileId])->getRowArray();

        if ($row === null) {
            return null;
        }

        return ['head' => self::values((string) base64_decode((string) $row['head'], true)), 'tail' => self::values((string) base64_decode((string) $row['tail'], true)), 'tailOffset' => (int) $row['tail_offset_ms']];
    }

    /** Raw Chromaprint output of a stretch of the first sound track, or null when FFmpeg failed. */
    private function listen(string $path, int $from, int $seconds): ?string
    {
        try {
            $result = $this->runner->run([
                $this->ffmpegPath, '-hide_banner', '-nostdin', '-v', 'error', '-threads', '1',
                '-ss', (string) $from, '-i', $path, '-t', (string) $seconds,
                '-map', '0:a:0', '-ac', '1', '-f', 'chromaprint', '-fp_format', 'raw', '-',
            ], timeoutSeconds: 300.0, maxOutputBytes: 1_048_576);
        } catch (ProcessException) {
            return null;
        }

        return $result->succeeded() && strlen($result->stdout) >= 4 ? $result->stdout : null;
    }

    /** @return list<int> */
    private static function values(string $raw): array
    {
        $raw = substr($raw, 0, strlen($raw) - strlen($raw) % 4);

        return $raw === '' ? [] : array_values(unpack('V*', $raw) ?: []);
    }

    private function t(string $name): string
    {
        return $this->db->prefixTable($name);
    }
}
