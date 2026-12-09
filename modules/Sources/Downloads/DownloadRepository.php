<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

use App\Database\Writes;
use Modules\Library\Repositories\Repository;

/**
 * Download tasks, one per item at most. A task is created for an item that has a file
 * address; whether it may run is decided by the policy when the worker takes it.
 */
final class DownloadRepository extends Repository
{
    /**
     * Asks for the download of one item, for example when an administrator picks it.
     *
     * @return int|null the task id, null when the item has no file address or already has a task
     */
    public function request(int $itemId): ?int
    {
        $item = $this->row('SELECT source_id, enclosure_url, found_by FROM ' . $this->table('external_items') . ' WHERE id = ?', [$itemId]);

        if ($item === null || $item['enclosure_url'] === null) {
            return null;
        }

        $approval = DownloadPolicy::needsApproval($item['found_by'] === null ? null : (string) $item['found_by']);
        $row      = $this->row(
            'INSERT INTO ' . $this->table('download_tasks') . ' (source_id, external_item_id, url, status, requires_approval) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (external_item_id) DO NOTHING RETURNING id',
            [(int) $item['source_id'], $itemId, (string) $item['enclosure_url'], $approval ? 'awaiting_approval' : 'queued', $approval],
        );

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * A download of a file address an administrator pasted for an episode: the address is theirs,
     * so there is nothing to approve. An earlier task that did not finish is replaced.
     *
     * @return int|null the task id, null when the episode was downloaded already or is being downloaded
     */
    public function requestLink(int $sourceId, int $itemId, string $url, int $adminId): ?int
    {
        $this->execute('DELETE FROM ' . $this->table('download_tasks') . " WHERE external_item_id = ? AND status IN ('failed', 'refused', 'awaiting_approval', 'queued')", [$itemId]);

        $row = $this->row(
            'INSERT INTO ' . $this->table('download_tasks') . ' (source_id, external_item_id, url, status, requires_approval, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT (external_item_id) DO NOTHING RETURNING id',
            [$sourceId, $itemId, $url, 'queued', false, $adminId],
        );

        return $row === null ? null : (int) $row['id'];
    }

    /** @return array{status: string, error: ?string}|null the latest task of an episode's item */
    public function ofItem(int $itemId): ?array
    {
        $row = $this->row('SELECT status, error FROM ' . $this->table('download_tasks') . ' WHERE external_item_id = ?', [$itemId]);

        return $row === null ? null : ['status' => (string) $row['status'], 'error' => $row['error'] === null ? null : (string) $row['error']];
    }

    /**
     * Tasks for the episodes people follow that are not in the library, from sources an
     * administrator authorized, with a file address.
     *
     * @return int the number of tasks created
     */
    public function queueWanted(): int
    {
        $trusted = "('" . implode("', '", DownloadPolicy::TRUSTED_METHODS) . "')";
        $this->execute(
            'INSERT INTO ' . $this->table('download_tasks') . " (source_id, external_item_id, url, status, requires_approval)
                SELECT i.source_id, i.id, i.enclosure_url,
                       CASE WHEN i.found_by IN {$trusted} THEN 'queued' ELSE 'awaiting_approval' END,
                       NOT COALESCE(i.found_by IN {$trusted}, false)
                FROM " . $this->table('external_items') . ' i
                JOIN ' . $this->table('external_sources') . ' s ON s.id = i.source_id AND s.enabled AND s.download_authorized
                JOIN ' . $this->table('tracked_episodes') . ' te ON te.series_id = i.series_id AND te.season_number = i.season_number AND te.episode_number = i.episode_number
                WHERE i.kind = \'episode\' AND i.match_status = \'matched\' AND i.enclosure_url IS NOT NULL
                  AND EXISTS (SELECT 1 FROM ' . $this->table('series_follows') . ' f WHERE f.series_id = i.series_id)
                  AND NOT EXISTS (SELECT 1 FROM ' . $this->table('title_files') . ' tf JOIN ' . $this->table('media_files') . " mf ON mf.id = tf.media_file_id AND mf.status = 'present' WHERE tf.title_id = te.title_id)
                ON CONFLICT (external_item_id) DO NOTHING",
            [],
        );

        return $this->db->affectedRows();
    }

    /** An administrator approves one download whose address did not come from the source's own interface. */
    public function approve(int $taskId, int $adminId): void
    {
        $this->execute(
            'UPDATE ' . $this->table('download_tasks') . " SET status = 'queued', approved_by = ?, approved_at = now() WHERE id = ? AND status = 'awaiting_approval'",
            [$adminId, $taskId],
        );
    }

    /**
     * @return list<int> tasks that are ready to run
     */
    public function queued(int $limit = 20): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->rows('SELECT id FROM ' . $this->table('download_tasks') . " WHERE status = 'queued' ORDER BY id LIMIT ?", [$limit]));
    }

    /**
     * @return array<string, mixed>|null the task with what its item says
     */
    public function find(int $taskId): ?array
    {
        return $this->row(
            'SELECT t.*, i.kind, i.name, i.season_number, i.episode_number, i.found_by FROM ' . $this->table('download_tasks') . ' t JOIN ' . $this->table('external_items') . ' i ON i.id = t.external_item_id WHERE t.id = ?',
            [$taskId],
        );
    }

    /** Takes a queued task for running; false when somebody else did. */
    public function start(int $taskId): bool
    {
        return Writes::update($this->db, $this->table('download_tasks'), "status = 'running', started_at = now(), error = NULL", [], "id = ? AND status = 'queued'", [$taskId]) !== [];
    }

    public function complete(int $taskId, int $size, string $sha256, string $destination): void
    {
        $this->execute(
            'UPDATE ' . $this->table('download_tasks') . " SET status = 'completed', size_bytes = ?, sha256 = ?, destination_path = ?, finished_at = now() WHERE id = ?",
            [$size, $sha256, $destination, $taskId],
        );
    }

    public function fail(int $taskId, string $error): void
    {
        $this->execute('UPDATE ' . $this->table('download_tasks') . " SET status = 'failed', error = ?, finished_at = now() WHERE id = ?", [$this->cleanText($error, 200), $taskId]);
    }

    public function refuse(int $taskId, string $reason): void
    {
        $this->execute('UPDATE ' . $this->table('download_tasks') . " SET status = 'refused', error = ?, finished_at = now() WHERE id = ?", [$reason, $taskId]);
    }

    /** What the imported files take together. */
    public function importedBytes(): int
    {
        return (int) ($this->row('SELECT COALESCE(SUM(size_bytes), 0) AS n FROM ' . $this->table('download_tasks') . " WHERE status = 'completed'")['n'] ?? 0);
    }

    /**
     * @return list<array<string, mixed>> newest first, with what the item says
     */
    public function forSource(int $sourceId, int $limit = 30): array
    {
        return $this->rows(
            'SELECT t.id, t.status, t.requires_approval, t.error, t.size_bytes, t.destination_path, t.created_at, i.name, i.season_number, i.episode_number
             FROM ' . $this->table('download_tasks') . ' t JOIN ' . $this->table('external_items') . ' i ON i.id = t.external_item_id WHERE t.source_id = ? ORDER BY t.id DESC LIMIT ?',
            [$sourceId, $limit],
        );
    }
}
