<?php

declare(strict_types=1);

namespace Modules\Library\Repositories;

use App\Database\Dialect;
use App\Database\Locks;
use AppDatabaseocks;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Scan\ScanKind;
use Modules\Library\Scan\ScanSummary;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryFolder;

/**
 * The libraries, library_folders and scan_runs tables.
 */
class LibraryRepository extends Repository
{
    public function find(int $id): ?Library
    {
        $row = $this->row('SELECT * FROM ' . $this->table('libraries') . ' WHERE id = ?', [$id]);

        return $row === null ? null : Library::fromRow($row);
    }

    /**
     * @return list<Library> Ordered by name.
     */
    public function all(): array
    {
        return array_map(Library::fromRow(...), $this->rows('SELECT * FROM ' . $this->table('libraries') . ' ORDER BY lower(name)'));
    }

    /** Names are unique among the libraries of one owner. */
    public function nameExists(string $name, ?int $ownerUserId = null, int $exceptId = 0): bool
    {
        return $this->row(
            'SELECT 1 FROM ' . $this->table('libraries') . ' WHERE lower(name) = lower(?) AND COALESCE(owner_user_id, 0) = ? AND id <> ?',
            [$name, $ownerUserId ?? 0, $exceptId],
        ) !== null;
    }

    public function update(int $id, string $name, ?int $scanIntervalMinutes, bool $enabled): void
    {
        $this->execute(
            'UPDATE ' . $this->table('libraries') . ' SET name = ?, scan_interval_minutes = ?, enabled = ?, updated_at = now() WHERE id = ?',
            [$name, $scanIntervalMinutes, $enabled, $id],
        );
    }

    public function insert(string $name, LibraryKind $kind, ?int $scanIntervalMinutes, ?int $ownerUserId = null): int
    {
        return (int) $this->row(
            'INSERT INTO ' . $this->table('libraries') . ' (name, kind, scan_interval_minutes, owner_user_id) VALUES (?, ?, ?, ?) RETURNING id',
            [$name, $kind->value, $scanIntervalMinutes, $ownerUserId],
        )['id'];
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table('libraries') . ' WHERE id = ?', [$id]);
    }

    public function findFolder(int $id): ?LibraryFolder
    {
        $row = $this->row('SELECT * FROM ' . $this->table('library_folders') . ' WHERE id = ?', [$id]);

        return $row === null ? null : LibraryFolder::fromRow($row);
    }

    /**
     * @return list<LibraryFolder> Of one library, or of all of them.
     */
    public function folders(?int $libraryId = null): array
    {
        $rows = $this->rows(
            'SELECT * FROM ' . $this->table('library_folders')
            . ($libraryId === null ? '' : ' WHERE library_id = ?') . ' ORDER BY id',
            $libraryId === null ? [] : [$libraryId],
        );

        return array_map(LibraryFolder::fromRow(...), $rows);
    }

    /**
     * Serializes folder changes, so that two requests cannot add overlapping folders.
     * Only meaningful inside a transaction.
     */
    public function lockFolders(): void
    {
        Locks::exclusive($this->db, $this->table('library_folders'));
    }

    public function insertFolder(int $libraryId, string $rootKey, string $relativePath): int
    {
        return (int) $this->row(
            'INSERT INTO ' . $this->table('library_folders') . ' (library_id, root_key, relative_path) VALUES (?, ?, ?) RETURNING id',
            [$libraryId, $rootKey, $relativePath],
        )['id'];
    }

    public function deleteFolder(int $id): void
    {
        $this->execute('DELETE FROM ' . $this->table('library_folders') . ' WHERE id = ?', [$id]);
    }

    /**
     * Enabled libraries whose scan interval has passed since their last run began.
     *
     * @return list<int>
     */
    public function dueForScan(): array
    {
        $rows = $this->rows(
            'SELECT l.id FROM ' . $this->table('libraries') . ' AS l
             WHERE l.enabled AND l.scan_interval_minutes IS NOT NULL
               AND NOT EXISTS (
                   SELECT 1 FROM ' . $this->table('scan_runs') . ' AS r
                   WHERE r.library_id = l.id
                     AND r.started_at > ' . Dialect::of($this->db)->nowMinusMinutesOf('l.scan_interval_minutes') . '
               )
             ORDER BY l.id',
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /**
     * Opens a scan run. A run still marked as running was left behind by a worker
     * that died, because only one scan of a library is queued or running.
     */
    public function startRun(int $libraryId, ScanKind $kind): int
    {
        $runs = $this->table('scan_runs');
        $this->execute(
            "UPDATE {$runs} SET status = 'failed', finished_at = now(), message = 'The scan did not finish.'
             WHERE library_id = ? AND status = 'running'",
            [$libraryId],
        );

        return (int) $this->row("INSERT INTO {$runs} (library_id, kind) VALUES (?, ?) RETURNING id", [$libraryId, $kind->value])['id'];
    }

    public function finishRun(int $runId, int $libraryId, ScanSummary $summary): void
    {
        $this->execute(
            'UPDATE ' . $this->table('scan_runs') . ' SET status = ?, finished_at = clock_timestamp(),
                 files_seen = ?, files_added = ?, files_changed = ?, files_moved = ?, files_missing = ?,
                 errors = ?, message = ?
             WHERE id = ?',
            [
                $summary->status->value, $summary->seen, $summary->added, $summary->changed, $summary->moved,
                $summary->missing, $summary->errors, $this->cleanText($summary->message()), $runId,
            ],
        );

        if ($summary->status->finished()) {
            $this->execute('UPDATE ' . $this->table('libraries') . ' SET last_scanned_at = now(), updated_at = now() WHERE id = ?', [$libraryId]);
        }
    }

    /**
     * @return list<array<string, mixed>> Newest first.
     */
    public function runs(int $libraryId, int $limit = 20): array
    {
        return $this->rows(
            'SELECT * FROM ' . $this->table('scan_runs') . ' WHERE library_id = ? ORDER BY id DESC LIMIT ?',
            [$libraryId, $limit],
        );
    }
}
