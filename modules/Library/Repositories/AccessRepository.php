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
     * The enabled libraries an account may see through its active grants (contract revision 2):
     * an "all" grant, which includes libraries made later, or a grant naming the library. Nothing is
     * visible without a grant, to a suspended account or after its access expired. Ownership and
     * the old share-with-everyone flag no longer widen access.
     *
     * @return list<Library> Ordered by name.
     */
    public function visibleTo(int $userId): array
    {
        $now  = time();
        $rows = $this->rows(
            'SELECT l.* FROM ' . $this->table('libraries') . " AS l
             WHERE l.enabled AND EXISTS (
                SELECT 1 FROM access_grants AS g
                JOIN account_access AS a ON a.user_id = g.user_id
                WHERE g.user_id = ? AND g.revoked_at IS NULL AND (g.expires_at IS NULL OR g.expires_at > ?)
                  AND a.status = 'active' AND (a.access_expires_at IS NULL OR a.access_expires_at > ?)
                  AND (g.scope = 'all' OR (g.scope = 'library' AND g.scope_id = l.id)))
             ORDER BY lower(l.name), l.id",
            [$userId, $now, $now],
        );

        return array_map(Library::fromRow(...), $rows);
    }

    /**
     * What single movies, series and collections the account's live grants give, apart from whole
     * libraries. Nothing for an account that is suspended or whose access has ended.
     *
     * @return list<array{scope: string, id: int}>
     */
    public function titleScopes(int $userId): array
    {
        $now  = time();
        $rows = $this->rows(
            "SELECT DISTINCT g.scope, g.scope_id FROM access_grants AS g
             JOIN account_access AS a ON a.user_id = g.user_id
             WHERE g.user_id = ? AND g.scope IN ('movie', 'series', 'collection') AND g.scope_id IS NOT NULL
               AND g.revoked_at IS NULL AND (g.expires_at IS NULL OR g.expires_at > ?)
               AND a.status = 'active' AND (a.access_expires_at IS NULL OR a.access_expires_at > ?)",
            [$userId, $now, $now],
        );

        return array_map(static fn (array $row): array => ['scope' => (string) $row['scope'], 'id' => (int) $row['scope_id']], $rows);
    }

    /**
     * The age limit stored with an account's other limits (PRO-05).
     *
     * @return array{max_age: int, allow_unrated: bool}|null null when the account has none
     */
    public function ageLimit(int $userId): ?array
    {
        $row = $this->row('SELECT max_age, allow_unrated FROM account_access WHERE user_id = ?', [$userId]);

        return $row === null || $row['max_age'] === null
            ? null
            : ['max_age' => (int) $row['max_age'], 'allow_unrated' => (int) $row['allow_unrated'] === 1];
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
            [$everyone, $libraryId],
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
