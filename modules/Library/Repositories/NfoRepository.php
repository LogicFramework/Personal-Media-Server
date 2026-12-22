<?php

declare(strict_types=1);

namespace Modules\Library\Repositories;

use App\Database\Writes;
use Modules\Library\Nfo\NfoEpisode;
use Modules\Library\Nfo\NfoFile;
use Modules\Library\Nfo\NfoInfo;
use Modules\Library\Nfo\NfoKind;
use Modules\Library\Scan\FoundFile;

/**
 * The media_nfo and media_file_nfo tables: NFO files found next to videos (REC-08).
 */
class NfoRepository extends Repository
{
    /**
     * @return array<int, array<string, array{id: int, size: int, modified: int}>> by folder id and relative path
     */
    public function ofLibrary(int $libraryId): array
    {
        $rows = $this->rows(
            'SELECT n.id, n.library_folder_id, n.relative_path, n.size_bytes, n.modified_epoch
             FROM ' . $this->table('media_nfo') . ' AS n
             JOIN ' . $this->table('library_folders') . ' AS d ON d.id = n.library_folder_id
             WHERE d.library_id = ?',
            [$libraryId],
        );
        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row['library_folder_id']][(string) $row['relative_path']] = [
                'id'       => (int) $row['id'],
                'size'     => (int) $row['size_bytes'],
                'modified' => (int) $row['modified_epoch'],
            ];
        }

        return $found;
    }

    /**
     * Stores what was read from an NFO file, new or changed.
     *
     * @param string|null $problem when $info is null: why the file cannot be used
     *
     * @return int its id
     */
    public function store(int $folderId, FoundFile $file, ?NfoInfo $info, ?string $problem): int
    {
        $values = [
            'size_bytes'     => $file->size,
            'modified_epoch' => $file->modifiedAt,
            'kind'           => $info?->kind->value,
            'problem'        => $info === null ? ($problem ?? 'not_nfo') : null,
            'tmdb_id'        => $info?->tmdbId,
            'imdb_id'        => $info?->imdbId,
            'tvdb_id'        => $info?->tvdbId,
            'title'          => $info?->title,
            'original_title' => $info?->originalTitle,
            'year'           => $info?->year,
            'plot'           => $info?->plot,
            'content_rating' => $info?->rating,
            'episodes'       => $info === null || $info->episodes === [] ? null : json_encode(array_map(
                static fn (NfoEpisode $e): array => [$e->season, $e->episode, $e->title],
                $info->episodes,
            ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
        $columns = array_keys($values);
        $update  = implode(', ', array_map(static fn (string $c): string => "{$c} = excluded.{$c}", $columns));

        // An upsert cannot answer with RETURNING on SQLite (App\Database\Sqlite\Connection).
        $this->execute(
            'INSERT INTO ' . $this->table('media_nfo') . ' (library_folder_id, relative_path, ' . implode(', ', $columns) . ', read_at)
             VALUES (?, ?, ' . implode(', ', array_fill(0, count($columns), '?')) . ", now())
             ON CONFLICT (library_folder_id, relative_path) DO UPDATE SET {$update}, read_at = excluded.read_at",
            [$folderId, $file->relativePath, ...array_values($values)],
        );

        return (int) $this->row(
            'SELECT id FROM ' . $this->table('media_nfo') . ' WHERE library_folder_id = ? AND relative_path = ?',
            [$folderId, $file->relativePath],
        )['id'];
    }

    /**
     * Forgets NFO files no longer found; the videos that used them stop using them.
     *
     * @param list<int> $ids
     */
    public function delete(array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->execute('DELETE FROM ' . $this->table('media_nfo') . ' WHERE id IN ?', [$chunk]);
        }
    }

    /**
     * @param list<int> $fileIds
     *
     * @return array<int, array{?int, ?int}> NFO and show NFO by media file id, for files that use one
     */
    public function links(array $fileIds): array
    {
        $links = [];

        foreach (array_chunk($fileIds, 500) as $chunk) {
            foreach ($this->rows('SELECT * FROM ' . $this->table('media_file_nfo') . ' WHERE media_file_id IN ?', [$chunk]) as $row) {
                $links[(int) $row['media_file_id']] = [
                    $row['nfo_id'] === null ? null : (int) $row['nfo_id'],
                    $row['show_nfo_id'] === null ? null : (int) $row['show_nfo_id'],
                ];
            }
        }

        return $links;
    }

    public function link(int $fileId, ?int $nfoId, ?int $showNfoId): void
    {
        if ($nfoId === null && $showNfoId === null) {
            $this->execute('DELETE FROM ' . $this->table('media_file_nfo') . ' WHERE media_file_id = ?', [$fileId]);

            return;
        }

        $this->execute(
            'INSERT INTO ' . $this->table('media_file_nfo') . ' (media_file_id, nfo_id, show_nfo_id) VALUES (?, ?, ?)
             ON CONFLICT (media_file_id) DO UPDATE SET nfo_id = excluded.nfo_id, show_nfo_id = excluded.show_nfo_id',
            [$fileId, $nfoId, $showNfoId],
        );
    }

    /**
     * Hands files whose NFO changed back to the catalog, like a renamed file, unless a person
     * decided their match (REC-07) or their name has not been read yet.
     *
     * @param list<int> $fileIds
     *
     * @return list<int> the files handed back
     */
    public function handBack(array $fileIds): array
    {
        $handed = [];

        foreach (array_chunk($fileIds, 500) as $chunk) {
            array_push($handed, ...array_map('intval', Writes::update(
                $this->db,
                $this->table('media_files'),
                "match_status = 'pending', match_confidence = NULL, updated_at = now()",
                [],
                "id IN ? AND match_status IN ('matched', 'review') AND parsed IS NOT NULL",
                [$chunk],
            )));
        }

        return $handed;
    }

    /**
     * @param list<int> $fileIds
     *
     * @return array<int, array{?NfoFile, ?NfoFile}> the NFO and the show NFO each file uses, by file id
     */
    public function ofFiles(array $fileIds): array
    {
        $found = [];
        $nfo   = $this->table('media_nfo');

        foreach (array_chunk($fileIds, 500) as $chunk) {
            $rows = $this->rows(
                "SELECT l.media_file_id, l.nfo_id, l.show_nfo_id, n.*
                 FROM {$this->table('media_file_nfo')} AS l
                 JOIN {$nfo} AS n ON n.id = l.nfo_id OR n.id = l.show_nfo_id
                 WHERE l.media_file_id IN ?",
                [$chunk],
            );

            foreach ($rows as $row) {
                $file           = (int) $row['media_file_id'];
                $found[$file] ??= [null, null];
                $found[$file][(int) $row['id'] === (int) $row['nfo_id'] ? 0 : 1] = self::file($row);
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function file(array $row): NfoFile
    {
        if ($row['kind'] === null) {
            return new NfoFile((string) $row['relative_path'], null, (string) $row['problem']);
        }

        $episodes = json_decode((string) ($row['episodes'] ?? '[]'), true);
        $int      = static fn (mixed $value): ?int => $value === null ? null : (int) $value;

        return new NfoFile((string) $row['relative_path'], new NfoInfo(
            NfoKind::from($row['kind']),
            $int($row['tmdb_id']),
            $row['imdb_id'],
            $int($row['tvdb_id']),
            $row['title'],
            $row['original_title'],
            $int($row['year']),
            $row['plot'],
            array_map(
                static fn (array $e): NfoEpisode => new NfoEpisode($int($e[0] ?? null), $int($e[1] ?? null), isset($e[2]) ? (string) $e[2] : null),
                array_values(array_filter(is_array($episodes) ? $episodes : [], is_array(...))),
            ),
            $row['content_rating'],
        ));
    }
}
