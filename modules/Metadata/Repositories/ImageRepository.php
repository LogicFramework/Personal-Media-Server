<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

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
            "DELETE FROM {$table} WHERE title_id = ? AND kind = ? AND source = 'tmdb' AND remote_path IS DISTINCT FROM ?",
            [$titleId, $kind->value, $remotePath],
        );

        if ($remotePath !== null) {
            $this->execute(
                "INSERT INTO {$table} (title_id, kind, remote_path) VALUES (?, ?, ?) ON CONFLICT (title_id, kind) DO NOTHING",
                [$titleId, $kind->value, $remotePath],
            );
        }
    }

    public function removeFromTmdb(int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table() . " WHERE title_id = ? AND source = 'tmdb'", [$titleId]);
    }

    /**
     * @return list<array{id: int, title_id: int, kind: string, remote_path: string}> those tried longest ago first
     */
    public function waiting(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'title_id'    => (int) $row['title_id'],
            'kind'        => $row['kind'],
            'remote_path' => $row['remote_path'],
        ], $this->rows(
            'SELECT id, title_id, kind, remote_path FROM ' . $this->table() . '
             WHERE local_name IS NULL AND remote_path IS NOT NULL
             ORDER BY attempted_at NULLS FIRST, id LIMIT ?',
            [$limit],
        ));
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
     * @return array{title_id: int, local_name: string}|null a downloaded image
     */
    public function find(int $id): ?array
    {
        $row = $this->rows('SELECT title_id, local_name FROM ' . $this->table() . ' WHERE id = ? AND local_name IS NOT NULL', [$id])[0] ?? null;

        return $row === null ? null : ['title_id' => (int) $row['title_id'], 'local_name' => $row['local_name']];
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
