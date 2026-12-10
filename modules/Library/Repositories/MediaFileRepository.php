<?php

declare(strict_types=1);

namespace Modules\Library\Repositories;

use App\Database\Dialect;
use App\Database\Writes;
use Modules\Library\Probe\MediaInfo;
use Modules\Library\Probe\StreamKind;
use Modules\Library\Recognition\ParsedName;
use Modules\Library\Scan\FoundFile;
use Modules\Library\Services\MediaFileRecord;
use Modules\Library\Subtitles\ExternalSubtitle;

/**
 * The media_files, media_streams and subtitles tables.
 */
class MediaFileRepository extends Repository
{
    private function columns(): string
    {
        return 'f.id, f.library_folder_id, f.relative_path, f.size_bytes, '
            . Dialect::of($this->db)->epoch('f.modified_at') . ' AS modified_epoch,
            f.fingerprint, f.status, f.probed_at, CAST(f.parsed IS NOT NULL AS int) AS is_parsed';
    }

    /**
     * @return list<MediaFileRecord>
     */
    public function ofLibrary(int $libraryId): array
    {
        $rows = $this->rows(
            'SELECT ' . $this->columns() . ' FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             WHERE d.library_id = ? ORDER BY f.id',
            [$libraryId],
        );

        return array_map(MediaFileRecord::fromRow(...), $rows);
    }

    public function insert(int $folderId, FoundFile $file, ?string $fingerprint): int
    {
        return (int) $this->row(
            'INSERT INTO ' . $this->table('media_files') . ' (library_folder_id, relative_path, size_bytes, modified_at, fingerprint)
             VALUES (?, ?, ?, to_timestamp(?), ?) RETURNING id',
            [$folderId, $file->relativePath, $file->size, $file->modifiedAt, $fingerprint],
        )['id'];
    }

    /**
     * New content under a known path. The row keeps its id and its match.
     */
    public function markChanged(int $id, FoundFile $file, ?string $fingerprint): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET size_bytes = ?, modified_at = to_timestamp(?), fingerprint = ?,
                 status = 'present', missing_since = NULL, probed_at = NULL, last_error = NULL, updated_at = now()
             WHERE id = ?",
            [$file->size, $file->modifiedAt, $fingerprint, $id],
        );
        $this->execute(
            'UPDATE ' . $this->table('subtitles') . " SET cache_status = 'none', cache_name = NULL, updated_at = now()
             WHERE media_file_id = ?",
            [$id],
        );
    }

    /**
     * The same content under a new path (LIB-07). The id, and with it everything
     * linked to the file, survives. The name is read again, so `parsed` is cleared,
     * and the catalog looks at the new one unless a person decided the match.
     */
    public function move(int $id, int $folderId, FoundFile $file): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET library_folder_id = ?, relative_path = ?, size_bytes = ?,
                 modified_at = to_timestamp(?), missing_since = NULL, parsed = NULL, updated_at = now(),
                 match_status = CASE WHEN match_status IN ('manual', 'ignored') THEN match_status ELSE 'pending' END,
                 match_confidence = CASE WHEN match_status IN ('manual', 'ignored') THEN match_confidence END,
                 status = CASE WHEN last_error IS NULL THEN 'present' ELSE 'error' END
             WHERE id = ?",
            [$folderId, $file->relativePath, $file->size, $file->modifiedAt, $id],
        );
    }

    /**
     * @param list<int> $ids
     */
    public function markMissing(array $ids): void
    {
        if ($ids !== []) {
            $this->execute(
                'UPDATE ' . $this->table('media_files') . " SET status = 'missing', missing_since = now(), updated_at = now()
                 WHERE id IN ? AND status <> 'missing'",
                [$ids],
            );
        }
    }

    /** A missing file found again unchanged. */
    public function restore(int $id): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET missing_since = NULL, updated_at = now(),
                 status = CASE WHEN last_error IS NULL THEN 'present' ELSE 'error' END
             WHERE id = ?",
            [$id],
        );
    }

    public function setFingerprint(int $id, string $fingerprint): void
    {
        $this->execute('UPDATE ' . $this->table('media_files') . ' SET fingerprint = ?, updated_at = now() WHERE id = ?', [$fingerprint, $id]);
    }

    /**
     * Stores what FFprobe found: the file's technical data, its streams and its
     * embedded subtitles. Call inside a transaction.
     */
    public function storeProbe(int $id, MediaInfo $info): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET container = ?, duration_ms = ?, bitrate = ?,
                 status = 'present', probed_at = now(), last_error = NULL, updated_at = now()
             WHERE id = ?",
            [$this->cleanText($info->container, 200), $info->durationMs, $info->bitrate, $id],
        );
        $this->execute('DELETE FROM ' . $this->table('media_streams') . ' WHERE media_file_id = ?', [$id]);

        $embedded = [];

        foreach ($info->streams as $stream) {
            $this->db->table('media_streams')->insert([
                'media_file_id' => $id,
                'stream_index'  => $stream->index,
                'kind'          => $stream->kind->value,
                'codec'         => $this->cleanText($stream->codec, 100),
                'profile'       => $this->cleanText($stream->profile, 100),
                'level'         => $stream->level,
                'width'         => $stream->width,
                'height'        => $stream->height,
                'bit_depth'     => $stream->bitDepth,
                'frame_rate'    => $stream->frameRate,
                'hdr_format'    => $stream->hdrFormat?->value,
                'channels'      => $stream->channels,
                'language'      => $stream->language,
                'label'         => $this->cleanText($stream->label, 200),
                'is_default'    => $stream->isDefault,
                'is_forced'     => $stream->isForced,
            ]);

            if ($stream->kind === StreamKind::Subtitle) {
                $embedded[(string) $stream->index] = [
                    'stream_index' => $stream->index,
                    'format'       => $this->cleanText($stream->codec, 100),
                    'is_text'      => $stream->isTextSubtitle,
                    'language'     => $stream->language,
                    'is_forced'    => $stream->isForced,
                    'is_sdh'       => $stream->isHearingImpaired,
                ];
            }
        }

        $this->syncSubtitles($id, 'embedded', 'stream_index', $embedded);
    }

    /**
     * Records that the file could not be read as video. Call inside a transaction.
     *
     * @param bool $examined False when the file could not even be opened: it is
     *                       then tried again by the next scan.
     */
    public function storeProbeFailure(int $id, string $error, bool $examined): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET status = 'error', last_error = ?, updated_at = now()
             WHERE id = ?",
            [$this->cleanText($error), $id],
        );

        if (! $examined) {
            return;
        }

        // What was read from the file earlier no longer applies to it.
        $this->execute(
            'UPDATE ' . $this->table('media_files') . ' SET probed_at = now(), container = NULL, duration_ms = NULL, bitrate = NULL
             WHERE id = ?',
            [$id],
        );
        $this->execute('DELETE FROM ' . $this->table('media_streams') . ' WHERE media_file_id = ?', [$id]);
        $this->syncSubtitles($id, 'embedded', 'stream_index', []);
    }

    /**
     * Stores what GuessIt read. A name that now reads differently (another parser
     * version, a new rule) is matched to the catalog again; one the administrator
     * decided about is left as decided.
     */
    public function storeParsed(int $id, ParsedName $parsed): void
    {
        $json    = json_encode((object) $parsed->raw, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $changed = "parsed IS NOT NULL AND parsed IS DISTINCT FROM ? AND match_status NOT IN ('manual', 'ignored', 'pending')";

        $this->execute(
            'UPDATE ' . $this->table('media_files') . " SET
                match_status = CASE WHEN {$changed} THEN 'pending' ELSE match_status END,
                match_confidence = CASE WHEN {$changed} THEN NULL ELSE match_confidence END,
                parsed = ?, updated_at = now()
             WHERE id = ?",
            [$json, $json, $json, $id],
        );
    }

    /**
     * @param list<int> $fileIds
     *
     * @return array<int, true> Those of the files that have external subtitle rows.
     */
    public function filesWithExternalSubtitles(array $fileIds): array
    {
        $found = [];

        foreach (array_chunk($fileIds, 1000) as $chunk) {
            $rows = $this->rows(
                'SELECT DISTINCT media_file_id FROM ' . $this->table('subtitles') . " WHERE source = 'external' AND media_file_id IN ?",
                [$chunk],
            );

            foreach ($rows as $row) {
                $found[(int) $row['media_file_id']] = true;
            }
        }

        return $found;
    }

    /**
     * Brings the external subtitle rows of a file in line with the files found.
     * Rows that stay keep their id and cached conversion. Call inside a transaction.
     *
     * @param string                 $prefix    Folder of the video below the library folder, "" or ending in "/".
     * @param list<ExternalSubtitle> $subtitles
     */
    public function storeExternalSubtitles(int $id, string $prefix, array $subtitles): void
    {
        $wanted = [];

        foreach ($subtitles as $subtitle) {
            $path = $prefix . $subtitle->relativePath;

            if (mb_check_encoding($path, 'UTF-8')) {
                $wanted[$path] = [
                    'relative_path' => $path,
                    'format'        => $subtitle->format->value,
                    'is_text'       => $subtitle->format->isText(),
                    'language'      => $subtitle->language,
                    'is_forced'     => $subtitle->isForced,
                    'is_sdh'        => $subtitle->isSdh,
                ];
            }
        }

        $this->syncSubtitles($id, 'external', 'relative_path', $wanted);
    }

    /**
     * Deletes the catalog entries of missing files. Only for an explicit
     * administrator action (LIB-06); media files are not touched.
     *
     * @return list<int> ids deleted
     */
    public function purgeMissing(int $libraryId): array
    {
        $ids = Writes::delete(
            $this->db,
            $this->table('media_files'),
            "status = 'missing' AND library_folder_id IN (SELECT id FROM " . $this->table('library_folders') . ' WHERE library_id = ?)',
            [$libraryId],
        );

        return array_map(intval(...), $ids);
    }

    /**
     * @return array<string, int> Number of files by status.
     */
    public function statusCounts(int $libraryId): array
    {
        $rows = $this->rows(
            'SELECT f.status, count(*) AS total FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             WHERE d.library_id = ? GROUP BY f.status',
            [$libraryId],
        );

        return array_map(intval(...), array_column($rows, 'total', 'status'));
    }

    /**
     * @param string $search part of the path, compared without case and accents; "" for all
     *
     * @return list<array<string, mixed>> id, relative_path, status and whether the
     *                                    file has been read (is_read), ordered by path.
     */
    public function listing(int $libraryId, int $limit, int $offset = 0, string $search = ''): array
    {
        [$where, $binds] = $this->listed($libraryId, $search);

        return $this->rows(
            'SELECT f.id, f.relative_path, f.status, CAST(f.probed_at IS NOT NULL AND f.container IS NOT NULL AS int) AS is_read
             FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             WHERE ' . $where . ' ORDER BY lower(f.relative_path), f.id LIMIT ? OFFSET ?',
            [...$binds, $limit, $offset],
        );
    }

    /** How many files listing() has for the same search. */
    public function countListed(int $libraryId, string $search = ''): int
    {
        [$where, $binds] = $this->listed($libraryId, $search);

        return (int) $this->row(
            'SELECT count(*) AS total FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             WHERE ' . $where,
            $binds,
        )['total'];
    }

    /**
     * @return array{string, list<int|string>} the condition and its values
     */
    private function listed(int $libraryId, string $search): array
    {
        if ($search === '') {
            return ['d.library_id = ?', [$libraryId]];
        }

        $sql = Dialect::of($this->db);

        return [
            'd.library_id = ? AND ' . $sql->like($sql->fold('f.relative_path'), $sql->fold('?')),
            [$libraryId, '%' . addcslashes($search, '\\%_') . '%'],
        ];
    }

    /**
     * @return list<int> ids of the libraries with recognized files that wait for the catalog
     */
    public function librariesWithPending(): array
    {
        $rows = $this->rows(
            'SELECT DISTINCT d.library_id FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . " AS d ON d.id = f.library_folder_id
             WHERE f.match_status = 'pending' AND f.parsed IS NOT NULL ORDER BY d.library_id",
        );

        return array_map(static fn (array $row): int => (int) $row['library_id'], $rows);
    }

    /**
     * @return list<array<string, mixed>> id, library_folder_id, relative_path, parsed and the library's kind.
     */
    public function pendingOfLibrary(int $libraryId, int $afterId, int $limit): array
    {
        return $this->rows(
            'SELECT f.id, f.library_folder_id, f.relative_path, f.parsed, l.kind
             FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             JOIN ' . $this->table('libraries') . " AS l ON l.id = d.library_id
             WHERE d.library_id = ? AND f.match_status = 'pending' AND f.parsed IS NOT NULL AND f.id > ?
             ORDER BY f.id LIMIT ?",
            [$libraryId, $afterId, $limit],
        );
    }

    /**
     * @return bool false unless the file is still pending, under this path, with a stored name
     */
    public function resolvePending(int $id, int $folderId, string $relativePath, string $status, ?float $confidence): bool
    {
        return Writes::update(
            $this->db,
            $this->table('media_files'),
            'match_status = ?, match_confidence = ?, updated_at = now()',
            [$status, $confidence],
            "id = ? AND library_folder_id = ? AND relative_path = ? AND match_status = 'pending' AND parsed IS NOT NULL",
            [$id, $folderId, $relativePath],
        ) !== [];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>> id, relative_path, status and duration_ms.
     */
    public function summaries(array $ids): array
    {
        $rows = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            array_push($rows, ...$this->rows(
                'SELECT id, relative_path, status, duration_ms FROM ' . $this->table('media_files') . ' WHERE id IN ?',
                [$chunk],
            ));
        }

        return $rows;
    }

    /**
     * The picture size of the first video stream of each file that has one.
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    public function pictureSizes(array $ids): array
    {
        $rows = [];

        foreach (array_chunk($ids, 1000) as $chunk) {
            array_push($rows, ...$this->rows(
                'SELECT s.media_file_id, s.width, s.height FROM ' . $this->table('media_streams') . " s
                 WHERE s.kind = 'video' AND s.media_file_id IN ? AND s.stream_index = (
                     SELECT min(f.stream_index) FROM " . $this->table('media_streams') . " f
                     WHERE f.media_file_id = s.media_file_id AND f.kind = 'video')",
                [$chunk],
            ));
        }

        return $rows;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>> by library and path
     */
    public function details(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->rows(
            'SELECT f.id, f.relative_path, f.status, f.match_status, f.parsed, d.root_key, d.relative_path AS folder_path,
                    l.id AS library_id, l.name AS library_name, l.kind
             FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             JOIN ' . $this->table('libraries') . ' AS l ON l.id = d.library_id
             WHERE f.id IN ? ORDER BY l.name, l.id, f.relative_path, f.id',
            [$ids],
        );
    }

    public function countInMatchState(string $state): int
    {
        return (int) $this->row('SELECT count(*) AS n FROM ' . $this->table('media_files') . ' WHERE match_status = ?', [$state])['n'];
    }

    /**
     * @return list<int>
     */
    public function idsInMatchState(string $state, int $limit, int $offset): array
    {
        $rows = $this->rows(
            'SELECT f.id FROM ' . $this->table('media_files') . ' AS f
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = f.library_folder_id
             JOIN ' . $this->table('libraries') . ' AS l ON l.id = d.library_id
             WHERE f.match_status = ? ORDER BY l.name, l.id, f.relative_path, f.id LIMIT ? OFFSET ?',
            [$state, $limit, $offset],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function setMatchState(int $id, string $state): void
    {
        $this->execute(
            'UPDATE ' . $this->table('media_files') . ' SET match_status = ?, match_confidence = NULL, updated_at = now()
             WHERE id = ?',
            [$state, $id],
        );
    }

    public function countInFolder(int $folderId): int
    {
        return (int) $this->row('SELECT count(*) AS n FROM ' . $this->table('media_files') . ' WHERE library_folder_id = ?', [$folderId])['n'];
    }

    /**
     * Deletes the catalog entries of a folder being removed by an administrator.
     *
     * @return list<int> ids deleted
     */
    public function deleteInFolder(int $folderId): array
    {
        $ids = Writes::delete($this->db, $this->table('media_files'), 'library_folder_id = ?', [$folderId]);

        return array_map(intval(...), $ids);
    }

    /**
     * @param array<array-key, array<string, mixed>> $wanted Column values by the value of $keyColumn.
     */
    private function syncSubtitles(int $fileId, string $source, string $keyColumn, array $wanted): void
    {
        $existing = $this->rows(
            'SELECT * FROM ' . $this->table('subtitles') . ' WHERE media_file_id = ? AND source = ?',
            [$fileId, $source],
        );

        foreach ($existing as $row) {
            $key = (string) $row[$keyColumn];

            if (! isset($wanted[$key])) {
                $this->db->table('subtitles')->where('id', $row['id'])->delete();

                continue;
            }

            if ($this->differs($row, $wanted[$key])) {
                $this->db->table('subtitles')->where('id', $row['id'])
                    ->set('updated_at', 'now()', false)->update($wanted[$key]);
            }

            unset($wanted[$key]);
        }

        foreach ($wanted as $values) {
            $this->db->table('subtitles')->insert(['media_file_id' => $fileId, 'source' => $source] + $values);
        }
    }

    /**
     * @param array<string, mixed> $row    As read from PostgreSQL: booleans are "t" and "f".
     * @param array<string, mixed> $values
     */
    private function differs(array $row, array $values): bool
    {
        foreach ($values as $column => $value) {
            $stored = $row[$column];

            if (is_bool($value) && $stored !== null) {
                $stored = in_array($stored, [true, 't', '1', 1], true);
            } elseif (is_int($value) && $stored !== null) {
                $stored = (int) $stored;
            }

            if ($stored !== $value) {
                return true;
            }
        }

        return false;
    }
}
