<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

use App\Database\Writes;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Metadata\Data\ImageKind;

/**
 * The images table. A row without a local name is waiting to be downloaded.
 */
class ImageRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Records which TMDB image a title has. Another picture gets a new row, and
     * with it a new address; a manually chosen one is left alone.
     *
     * @param string|null $remotePath null when TMDB has none
     */
    public function want(int $titleId, ImageKind $kind, ?string $remotePath): void
    {
        $table = $this->table();

        $this->execute(
            "DELETE FROM {$table} WHERE title_id = ? AND kind = ?
             AND ((source = 'tmdb' AND remote_path IS DISTINCT FROM ?) OR (source = 'frame' AND ? IS NOT NULL))",
            [$titleId, $kind->value, $remotePath, $remotePath],
        );

        if ($remotePath !== null) {
            $this->execute(
                "INSERT INTO {$table} (title_id, kind, remote_path) VALUES (?, ?, ?) ON CONFLICT (title_id, kind) DO NOTHING",
                [$titleId, $kind->value, $remotePath],
            );
        }
    }

    /**
     * Like want(), for a collection: only its poster and backdrop.
     *
     * @param string|null $remotePath null when TMDB has none
     */
    public function wantForCollection(int $collectionId, ImageKind $kind, ?string $remotePath): void
    {
        $table = $this->table();

        $this->execute(
            "DELETE FROM {$table} WHERE collection_id = ? AND kind = ? AND source = 'tmdb' AND remote_path IS DISTINCT FROM ?",
            [$collectionId, $kind->value, $remotePath],
        );

        if ($remotePath !== null) {
            $this->execute(
                "INSERT INTO {$table} (collection_id, kind, remote_path) VALUES (?, ?, ?) ON CONFLICT (collection_id, kind) DO NOTHING",
                [$collectionId, $kind->value, $remotePath],
            );
        }
    }

    /**
     * Like want(), for the photograph of a person.
     *
     * @param string|null $remotePath null when TMDB has none
     */
    public function wantForPerson(int $personId, ?string $remotePath): void
    {
        $table = $this->table();
        $kind  = ImageKind::Portrait->value;

        $this->execute(
            "DELETE FROM {$table} WHERE person_id = ? AND kind = ? AND source = 'tmdb' AND remote_path IS DISTINCT FROM ?",
            [$personId, $kind, $remotePath],
        );

        if ($remotePath !== null) {
            $this->execute(
                "INSERT INTO {$table} (person_id, kind, remote_path) VALUES (?, ?, ?) ON CONFLICT (person_id, kind) DO NOTHING",
                [$personId, $kind, $remotePath],
            );
        }
    }

    /**
     * @param list<int> $personIds
     *
     * @return array<int, int> id of the downloaded photograph, by person id
     */
    public function ofPeople(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT id, person_id FROM ' . $this->table() . ' WHERE person_id IN ? AND kind = ? AND local_name IS NOT NULL',
            [$personIds, ImageKind::Portrait->value],
        );

        return array_map('intval', array_column($rows, 'id', 'person_id'));
    }

    /**
     * Removes the pictures of these collections, which are about to be deleted.
     *
     * @param list<int> $collectionIds
     *
     * @return list<string> local names of the files to delete
     */
    public function removeOfCollections(array $collectionIds): array
    {
        if ($collectionIds === []) {
            return [];
        }

        return array_values(array_filter(Writes::delete($this->db, $this->table(), 'collection_id IN ?', [$collectionIds], 'local_name')));
    }

    public function removeFromTmdb(int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table() . " WHERE title_id = ? AND source = 'tmdb'", [$titleId]);
    }

    /**
     * Pictures not downloaded yet and, if asked for, those downloaded so long
     * ago that they are to be fetched again.
     *
     * @return list<array{id: int, title_id: int|null, collection_id: int|null, person_id: int|null, kind: string, remote_path: string}> those tried longest ago first
     */
    public function waiting(int $limit, ?int $staleAfterDays = null): array
    {
        $stale = $staleAfterDays === null ? '' : "OR (source = 'tmdb' AND fetched_at < days_ago(?)
                  AND attempted_at < days_ago(1))";

        return array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'title_id'      => $row['title_id'] === null ? null : (int) $row['title_id'],
            'collection_id' => $row['collection_id'] === null ? null : (int) $row['collection_id'],
            'person_id'     => $row['person_id'] === null ? null : (int) $row['person_id'],
            'kind'          => $row['kind'],
            'remote_path'   => $row['remote_path'],
        ], $this->rows(
            'SELECT id, title_id, collection_id, person_id, kind, remote_path FROM ' . $this->table() . "
             WHERE remote_path IS NOT NULL AND source <> 'frame' AND (local_name IS NULL {$stale})
             ORDER BY attempted_at NULLS FIRST, id LIMIT ?",
            $staleAfterDays === null ? [$limit] : [$staleAfterDays, $limit],
        ));
    }

    /**
     * Which episodes need a frame taken from their file: those without a picture, those whose
     * frame was taken from something else and those whose frame was lost with the cache.
     *
     * @param array<int, string> $sources by title id
     *
     * @return list<int>
     */
    public function framesWanted(array $sources): array
    {
        $kept = [];

        foreach (array_chunk(array_keys($sources), 500) as $ids) {
            foreach (
                $this->rows(
                    'SELECT title_id, source, remote_path, local_name, attempted_at FROM ' . $this->table() . ' WHERE title_id IN ? AND kind = ?',
                    [$ids, ImageKind::Still->value],
                ) as $row
            ) {
                $titleId = (int) $row['title_id'];

                if ($row['source'] !== 'frame' || ($row['remote_path'] === $sources[$titleId] && ($row['local_name'] !== null || $row['attempted_at'] !== null))) {
                    $kept[$titleId] = true;
                }
            }
        }

        return array_keys(array_diff_key($sources, $kept));
    }

    /**
     * A frame gets a new row, and with it a new address. A picture from elsewhere that arrived
     * meanwhile is kept.
     *
     * @param array{name: string, width: int, height: int}|null $file null when no frame could be taken
     */
    public function saveFrame(int $titleId, string $source, ?array $file): void
    {
        $table = $this->table();
        $still = ImageKind::Still->value;

        $this->execute("DELETE FROM {$table} WHERE title_id = ? AND kind = ? AND source = 'frame'", [$titleId, $still]);
        $this->execute(
            "INSERT INTO {$table} (title_id, kind, source, remote_path, local_name, width, height, attempted_at, fetched_at)
             VALUES (?, ?, 'frame', ?, ?, ?, ?, now(), now()) ON CONFLICT (title_id, kind) DO NOTHING",
            [$titleId, $still, $source, $file['name'] ?? null, $file['width'] ?? null, $file['height'] ?? null],
        );
    }

    public function stored(int $id, string $localName, int $width, int $height): void
    {
        $this->execute(
            'UPDATE ' . $this->table() . ' SET local_name = ?, width = ?, height = ?, fetched_at = now(), attempted_at = now()
             WHERE id = ?',
            [$localName, $width, $height, $id],
        );
    }

    public function touch(int $id): void
    {
        $this->execute('UPDATE ' . $this->table() . ' SET attempted_at = now() WHERE id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table() . ' WHERE id = ?', [$id]);
    }

    /**
     * Removes the TMDB pictures of these titles, downloaded or waiting.
     *
     * @param list<int> $titleIds
     *
     * @return list<string> local names of the files to delete
     */
    public function removeTmdbOfTitles(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        return array_values(array_filter(Writes::delete($this->db, $this->table(), "title_id IN ? AND source = 'tmdb'", [$titleIds], 'local_name')));
    }

    /**
     * Gives up the downloaded copies fetched longer ago than this. The rows wait
     * for a new download.
     *
     * @return list<string> local names of the files to delete
     */
    public function expireTmdb(int $days): array
    {
        $old  = "source = 'tmdb' AND fetched_at < days_ago(?)";
        $rows = $this->rows('SELECT local_name FROM ' . $this->table() . " WHERE {$old}", [$days]);
        $this->execute(
            'UPDATE ' . $this->table() . " SET local_name = NULL, width = NULL, height = NULL, fetched_at = NULL,
                 attempted_at = NULL WHERE {$old}",
            [$days],
        );

        return array_values(array_filter(array_column($rows, 'local_name')));
    }

    /** Puts a downloaded image back in line, because its file is gone. */
    public function lost(int $id): void
    {
        $this->execute(
            'UPDATE ' . $this->table() . ' SET local_name = NULL, fetched_at = NULL, attempted_at = NULL WHERE id = ?',
            [$id],
        );
    }

    /**
     * @return array<string, int> id by local name, of every downloaded image
     */
    public function localNames(): array
    {
        $rows = $this->rows('SELECT id, local_name FROM ' . $this->table() . ' WHERE local_name IS NOT NULL', []);

        return array_map('intval', array_column($rows, 'id', 'local_name'));
    }

    /**
     * @return array{title_id: int|null, collection_id: int|null, person_id: int|null, local_name: string}|null a downloaded image
     */
    public function find(int $id): ?array
    {
        $row = $this->rows(
            'SELECT title_id, collection_id, person_id, local_name FROM ' . $this->table() . ' WHERE id = ? AND local_name IS NOT NULL',
            [$id],
        )[0] ?? null;

        return $row === null ? null : [
            'title_id'      => $row['title_id'] === null ? null : (int) $row['title_id'],
            'collection_id' => $row['collection_id'] === null ? null : (int) $row['collection_id'],
            'person_id'     => $row['person_id'] === null ? null : (int) $row['person_id'],
            'local_name'    => $row['local_name'],
        ];
    }

    /**
     * @param list<int> $collectionIds
     *
     * @return array<int, int> id of the downloaded image of this kind, by collection id
     */
    public function ofCollections(array $collectionIds, string $kind): array
    {
        if ($collectionIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT id, collection_id FROM ' . $this->table() . ' WHERE collection_id IN ? AND kind = ? AND local_name IS NOT NULL',
            [$collectionIds, $kind],
        );

        return array_map('intval', array_column($rows, 'id', 'collection_id'));
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, int> id of the downloaded image of this kind, by title id
     */
    public function ofTitles(array $titleIds, string $kind): array
    {
        if ($titleIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT id, title_id FROM ' . $this->table() . ' WHERE title_id IN ? AND kind = ? AND local_name IS NOT NULL',
            [$titleIds, $kind],
        );

        return array_map('intval', array_column($rows, 'id', 'title_id'));
    }

    private function table(): string
    {
        return $this->db->prefixTable('images');
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $binds): array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if (! is_object($result)) {
            throw new DatabaseException('Image query failed.');
        }

        return $result->getResultArray();
    }

    /**
     * @param list<mixed> $binds
     */
    private function execute(string $sql, array $binds): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Image query failed.');
        }
    }
}
