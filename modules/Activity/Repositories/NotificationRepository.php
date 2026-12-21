<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use Modules\Catalog\Services\TitleSubquery;

/**
 * The notifications table and what each account has read of it: every row up to its mark, and
 * single rows read one by one after that.
 */
final class NotificationRepository extends Repository
{
    /**
     * Movies and episodes not announced yet; a title announced before is left as it is.
     *
     * @param list<array{id: int, kind: string, added_at: string}> $titles
     */
    public function addTitles(array $titles): void
    {
        $table = $this->table('notifications');

        foreach (array_chunk($titles, 300) as $chunk) {
            $binds = [];

            foreach ($chunk as $title) {
                array_push($binds, $title['kind'], $title['id'], $title['added_at']);
            }

            $this->execute(
                "INSERT OR IGNORE INTO {$table} (kind, title_id, created_at) VALUES "
                . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')),
                $binds,
            );
        }
    }

    /** A version announced before is left as it is. */
    public function addUpdate(string $version, string $at): void
    {
        $this->execute(
            'INSERT OR IGNORE INTO ' . $this->table('notifications') . " (kind, version, created_at) VALUES ('update', ?, ?)",
            [$version, $at],
        );
    }

    public function pruneBefore(string $at): void
    {
        $this->execute('DELETE FROM ' . $this->table('notifications') . ' WHERE created_at < ?', [$at]);
    }

    /**
     * Newest first.
     *
     * @return list<array{id: int, kind: string, title_id: ?int, version: ?string, created_at: string, read: bool}>
     */
    public function visible(int $userId, bool $admin, ?TitleSubquery $titles, string $since, int $limit): array
    {
        $where = $this->audience($admin, $titles, $binds);

        if ($where === null) {
            return [];
        }

        $rows = $this->rows(
            'SELECT n.id, n.kind, n.title_id, n.version, n.created_at,
                 (n.id <= COALESCE((SELECT m.read_through FROM ' . $this->table('notification_marks') . ' AS m WHERE m.user_id = ?), 0)
                  OR EXISTS (SELECT 1 FROM ' . $this->table('notification_reads') . ' AS r WHERE r.user_id = ? AND r.notification_id = n.id)) AS is_read
             FROM ' . $this->table('notifications') . " AS n
             WHERE n.created_at >= ? AND ({$where})
             ORDER BY n.created_at DESC, n.id DESC
             LIMIT ?",
            [$userId, $userId, $since, ...$binds, $limit],
        );

        return array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'kind'       => (string) $r['kind'],
            'title_id'   => $r['title_id'] === null ? null : (int) $r['title_id'],
            'version'    => $r['version'] === null ? null : (string) $r['version'],
            'created_at' => (string) $r['created_at'],
            'read'       => (int) $r['is_read'] === 1,
        ], $rows);
    }

    public function unread(int $userId, bool $admin, ?TitleSubquery $titles, string $since): int
    {
        $where = $this->audience($admin, $titles, $binds);

        if ($where === null) {
            return 0;
        }

        $row = $this->rows(
            'SELECT COUNT(*) AS unread FROM ' . $this->table('notifications') . ' AS n
             WHERE n.created_at >= ? AND n.id > COALESCE((SELECT m.read_through FROM ' . $this->table('notification_marks') . ' AS m WHERE m.user_id = ?), 0)
               AND NOT EXISTS (SELECT 1 FROM ' . $this->table('notification_reads') . " AS r WHERE r.user_id = ? AND r.notification_id = n.id)
               AND ({$where})",
            [$since, $userId, $userId, ...$binds],
        );

        return (int) ($row[0]['unread'] ?? 0);
    }

    /** @param non-empty-list<int> $ids rows that do not exist are passed over */
    public function markRead(int $userId, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->execute(
                'INSERT OR IGNORE INTO ' . $this->table('notification_reads') . ' (user_id, notification_id)
                 SELECT ?, id FROM ' . $this->table('notifications') . ' WHERE id IN ?',
                [$userId, $chunk],
            );
        }
    }

    /** Everything there is now counts as read; the single marks below it are no longer needed. */
    public function markAll(int $userId): void
    {
        $through = (int) ($this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM ' . $this->table('notifications'), [])[0]['id'] ?? 0);

        $this->execute(
            'INSERT INTO ' . $this->table('notification_marks') . ' (user_id, read_through) VALUES (?, ?)
             ON CONFLICT (user_id) DO UPDATE SET read_through = MAX(read_through, excluded.read_through)',
            [$userId, $through],
        );
        $this->execute('DELETE FROM ' . $this->table('notification_reads') . ' WHERE user_id = ? AND notification_id <= ?', [$userId, $through]);
    }

    /** The newest row's id; 0 when there is none. Ids only grow (AUTOINCREMENT). */
    public function latestId(): int
    {
        return (int) ($this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM ' . $this->table('notifications'), [])[0]['id'] ?? 0);
    }

    /**
     * Rows after an id, oldest first, whoever may hear of them.
     *
     * @return list<array{id: int, kind: string, title_id: ?int, version: ?string, created_at: string}>
     */
    public function after(int $id, int $limit): array
    {
        $rows = $this->rows(
            'SELECT id, kind, title_id, version, created_at FROM ' . $this->table('notifications') . ' WHERE id > ? ORDER BY id LIMIT ?',
            [$id, $limit],
        );

        return array_map(static fn (array $r): array => [
            'id'         => (int) $r['id'],
            'kind'       => (string) $r['kind'],
            'title_id'   => $r['title_id'] === null ? null : (int) $r['title_id'],
            'version'    => $r['version'] === null ? null : (string) $r['version'],
            'created_at' => (string) $r['created_at'],
        ], $rows);
    }

    /**
     * Which rows the account may hear of: updates for administrators, titles it may see.
     *
     * @param list<mixed>|null $binds set to the placeholders' values
     *
     * @param-out list<mixed> $binds
     */
    private function audience(bool $admin, ?TitleSubquery $titles, ?array &$binds): ?string
    {
        $binds = [];
        $parts = [];

        if ($admin) {
            $parts[] = "n.kind = 'update'";
        }

        if ($titles !== null) {
            $parts[] = "(n.kind IN ('movie', 'episode') AND n.title_id IN ({$titles->sql}))";
            $binds   = $titles->binds;
        }

        return $parts === [] ? null : implode(' OR ', $parts);
    }
}
