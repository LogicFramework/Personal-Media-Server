<?php

declare(strict_types=1);

namespace Modules\Subtitles\Repositories;

use Modules\Library\Repositories\Repository;

/**
 * Cached searches, requested downloads and the `downloaded` rows of `subtitles`.
 */
class SubtitleSearchRepository extends Repository
{
    /** Whole seconds since the time in a column. */
    private function ago(string $column): string
    {
        return "CAST(strftime('%s', 'now') AS INTEGER) - CAST(strftime('%s', {$column}) AS INTEGER)";
    }

    /**
     * @return array<string, mixed>|null
     */
    public function search(int $fileId, string $provider, string $language): ?array
    {
        return $this->row(
            'SELECT *, ' . $this->ago('requested_at') . ' AS requested_ago, ' . $this->ago('fetched_at') . ' AS fetched_ago FROM '
            . $this->table('subtitle_searches') . ' WHERE media_file_id = ? AND provider = ? AND language = ?',
            [$fileId, $provider, $language],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function searchById(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('subtitle_searches') . ' WHERE id = ?', [$id]);
    }

    /**
     * Starts or restarts a search: pending, without the old results.
     *
     * @param array<string, mixed> $query
     */
    public function markPending(int $fileId, string $provider, string $language, array $query): int
    {
        $this->execute(
            'INSERT INTO ' . $this->table('subtitle_searches') . " (media_file_id, provider, language, query, status)
             VALUES (?, ?, ?, ?, 'pending')
             ON CONFLICT (media_file_id, provider, language) DO UPDATE
             SET query = EXCLUDED.query, status = 'pending', error_code = NULL, results = '[]', requested_at = now(), fetched_at = NULL",
            [$fileId, $provider, $language, json_encode($query, JSON_THROW_ON_ERROR)],
        );
        $row = $this->row(
            'SELECT id FROM ' . $this->table('subtitle_searches') . ' WHERE media_file_id = ? AND provider = ? AND language = ?',
            [$fileId, $provider, $language],
        );

        return (int) $row['id'];
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    public function completeSearch(int $id, array $results): void
    {
        $this->execute(
            'UPDATE ' . $this->table('subtitle_searches') . " SET status = 'ready', error_code = NULL, results = ?, fetched_at = now() WHERE id = ?",
            [json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), $id],
        );
    }

    public function failSearch(int $id, string $code): void
    {
        $this->execute('UPDATE ' . $this->table('subtitle_searches') . " SET status = 'failed', error_code = ?, results = '[]' WHERE id = ?", [$code, $id]);
    }

    /**
     * @return list<array<string, mixed>> the ready searches of a file
     */
    public function readySearches(int $fileId): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('subtitle_searches') . " WHERE media_file_id = ? AND status = 'ready'", [$fileId]);
    }

    public function searchesSince(int $seconds): int
    {
        return (int) $this->row(
            'SELECT count(*) AS n FROM ' . $this->table('subtitle_searches') . ' WHERE requested_at > seconds_ago(?)',
            [$seconds],
        )['n'];
    }

    public function downloadsSince(int $seconds): int
    {
        return (int) $this->row(
            'SELECT count(*) AS n FROM ' . $this->table('subtitle_downloads') . ' WHERE created_at > seconds_ago(?)',
            [$seconds],
        )['n'];
    }

    /**
     * @param array<string, mixed> $candidate
     */
    public function createDownload(int $fileId, ?int $profileId, string $provider, string $candidateId, string $language, array $candidate): int
    {
        $row = $this->row(
            'INSERT INTO ' . $this->table('subtitle_downloads') . " (media_file_id, profile_id, provider, candidate_id, language, candidate, status)
             VALUES (?, ?, ?, ?, ?, ?, 'queued') RETURNING id",
            [$fileId, $profileId, $provider, $candidateId, $language, json_encode($candidate, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
        );

        return (int) $row['id'];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function download(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('subtitle_downloads') . ' WHERE id = ?', [$id]);
    }

    /**
     * The latest request for this subtitle of this file.
     *
     * @return array<string, mixed>|null
     */
    public function latestDownload(int $fileId, string $provider, string $candidateId): ?array
    {
        return $this->row(
            'SELECT d.*, s.id AS present FROM ' . $this->table('subtitle_downloads') . ' AS d
             LEFT JOIN ' . $this->table('subtitles') . ' AS s ON s.id = d.subtitle_id
             WHERE d.media_file_id = ? AND d.provider = ? AND d.candidate_id = ? ORDER BY d.id DESC LIMIT 1',
            [$fileId, $provider, $candidateId],
        );
    }

    public function completeDownload(int $id, int $subtitleId): void
    {
        $this->execute('UPDATE ' . $this->table('subtitle_downloads') . " SET status = 'ready', error_code = NULL, subtitle_id = ?, updated_at = now() WHERE id = ?", [$subtitleId, $id]);
    }

    public function failDownload(int $id, string $code): void
    {
        $this->execute('UPDATE ' . $this->table('subtitle_downloads') . " SET status = 'failed', error_code = ?, updated_at = now() WHERE id = ?", [$code, $id]);
    }

    /**
     * @return array<string, mixed>|null the subtitles row
     */
    public function subtitle(int $id): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('subtitles') . ' WHERE id = ?', [$id]);
    }

    /**
     * @return list<string|null> languages of every subtitle of the file, as stored
     */
    public function subtitleLanguages(int $fileId): array
    {
        return array_column($this->rows('SELECT language FROM ' . $this->table('subtitles') . ' WHERE media_file_id = ?', [$fileId]), 'language');
    }

    /**
     * Adds a downloaded subtitle; the same file again is the same row.
     */
    public function addDownloaded(int $fileId, string $relativePath, string $format, string $language, bool $sdh): int
    {
        $this->execute(
            'INSERT INTO ' . $this->table('subtitles') . " (media_file_id, source, relative_path, format, is_text, language, is_sdh)
             VALUES (?, 'downloaded', ?, ?, true, ?, ?)
             ON CONFLICT (media_file_id, relative_path) WHERE source = 'downloaded' DO UPDATE
             SET language = EXCLUDED.language, is_sdh = EXCLUDED.is_sdh, updated_at = now()",
            [$fileId, $relativePath, $format, $language, $sdh],
        );
        $row = $this->row(
            'SELECT id FROM ' . $this->table('subtitles') . " WHERE media_file_id = ? AND relative_path = ? AND source = 'downloaded'",
            [$fileId, $relativePath],
        );

        return (int) $row['id'];
    }

    public function deleteSubtitle(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table('subtitles') . " WHERE id = ? AND source = 'downloaded'", [$id]);
    }

    /** Whether any subtitle row still names this stored file. */
    public function isStored(string $relativePath): bool
    {
        return $this->row('SELECT 1 AS found FROM ' . $this->table('subtitles') . " WHERE source = 'downloaded' AND relative_path = ? LIMIT 1", [$relativePath]) !== null;
    }
}
