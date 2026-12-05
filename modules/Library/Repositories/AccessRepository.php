<?php

declare(strict_types=1);

namespace Modules\Library\Repositories;

use Modules\Library\Services\FolderGrant;
use Modules\Library\Services\Library;

/**
 * Who may use what: the library_shares and account_folders tables.
 */
class AccessRepository extends Repository
{
    /**
     * An account's own libraries, and the enabled ones shared with it.
     *
     * @return list<Library> Ordered by name.
     */
    public function visibleTo(int $userId): array
    {
        $rows = $this->rows(
            'SELECT l.* FROM ' . $this->table('libraries') . ' AS l
             WHERE l.owner_user_id = ?
                OR (l.enabled AND (l.shared_all OR EXISTS (
                    SELECT 1 FROM ' . $this->table('library_shares') . ' AS s
                    WHERE s.library_id = l.id AND s.user_id = ?)))
             ORDER BY lower(l.name), l.id',
            [$userId, $userId],
        );

        return array_map(Library::fromRow(...), $rows);
    }

    /**
     * @return list<int>
     */
    public function sharedWith(int $libraryId): array
    {
        $rows = $this->rows('SELECT user_id FROM ' . $this->table('library_shares') . ' WHERE library_id = ? ORDER BY user_id', [$libraryId]);

        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /**
     * @param list<int> $userIds
     */
    public function replaceSharing(int $libraryId, bool $everyone, array $userIds): void
    {
        $this->execute(
            'UPDATE ' . $this->table('libraries') . ' SET shared_all = ?, updated_at = now() WHERE id = ?',
            [$everyone ? 'true' : 'false', $libraryId],
        );
        $this->execute('DELETE FROM ' . $this->table('library_shares') . ' WHERE library_id = ?', [$libraryId]);

        foreach ($userIds as $userId) {
            $this->execute('INSERT INTO ' . $this->table('library_shares') . ' (library_id, user_id) VALUES (?, ?)', [$libraryId, $userId]);
        }
    }

    /**
     * @return list<FolderGrant> Of one account, or of all of them.
     */
    public function grants(?int $userId = null): array
    {
        $rows = $this->rows(
            'SELECT * FROM ' . $this->table('account_folders')
            . ($userId === null ? '' : ' WHERE user_id = ?') . ' ORDER BY user_id, root_key, relative_path',
            $userId === null ? [] : [$userId],
        );

        return array_map(FolderGrant::fromRow(...), $rows);
    }

    public function findGrant(int $id): ?FolderGrant
    {
        $row = $this->row('SELECT * FROM ' . $this->table('account_folders') . ' WHERE id = ?', [$id]);

        return $row === null ? null : FolderGrant::fromRow($row);
    }

    /**
     * @return bool false when the account already has exactly this folder
     */
    public function insertGrant(int $userId, string $rootKey, string $relativePath): bool
    {
        return $this->row(
            'INSERT INTO ' . $this->table('account_folders') . ' (user_id, root_key, relative_path) VALUES (?, ?, ?)
             ON CONFLICT DO NOTHING RETURNING id',
            [$userId, $rootKey, $relativePath],
        ) !== null;
    }

    public function deleteGrant(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table('account_folders') . ' WHERE id = ?', [$id]);
    }
}
