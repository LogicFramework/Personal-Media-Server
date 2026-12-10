<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use DateTimeInterface;
use Modules\Catalog\Services\TitleSubquery;

/**
 * The watch_history table.
 */
class HistoryRepository extends Repository
{
    /**
     * @return array{id: int, ended_at: string, completed: bool}|null the latest viewing of a title on a target
     */
    public function latest(int $profileId, int $titleId, string $target): ?array
    {
        $row = $this->rows(
            'SELECT id, ended_at, completed AS completed FROM ' . $this->table('watch_history') . '
             WHERE profile_id = ? AND title_id = ? AND target = ? ORDER BY ended_at DESC, id DESC LIMIT 1',
            [$profileId, $titleId, $target],
        )[0] ?? null;

        return $row === null
            ? null
            : ['id' => (int) $row['id'], 'ended_at' => $row['ended_at'], 'completed' => (int) $row['completed'] === 1];
    }

    public function insert(int $profileId, int $titleId, string $target, DateTimeInterface $at, bool $completed): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('watch_history') . ' (profile_id, title_id, started_at, ended_at, completed, target)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$profileId, $titleId, $this->timestamp($at), $this->timestamp($at), $completed, $target],
        );
    }

    public function extend(int $id, DateTimeInterface $at, bool $completed): void
    {
        $this->execute(
            'UPDATE ' . $this->table('watch_history') . ' SET ended_at = ?, completed = completed OR ? WHERE id = ?',
            [$this->timestamp($at), $completed, $id],
        );
    }

    /**
     * @param TitleSubquery $titles those that may be shown
     */
    public function count(int $profileId, TitleSubquery $titles): int
    {
        return (int) $this->rows(
            'SELECT count(*) AS n FROM ' . $this->table('watch_history') . "
             WHERE profile_id = ? AND title_id IN ({$titles->sql})",
            [$profileId, ...$titles->binds],
        )[0]['n'];
    }

    /**
     * @param TitleSubquery $titles those that may be shown
     *
     * @return list<array<string, mixed>> latest first
     */
    public function page(int $profileId, TitleSubquery $titles, int $limit, int $offset): array
    {
        return $this->rows(
            'SELECT id, title_id, started_at, ended_at, completed AS completed, target
             FROM ' . $this->table('watch_history') . "
             WHERE profile_id = ? AND title_id IN ({$titles->sql}) ORDER BY ended_at DESC, id DESC LIMIT ? OFFSET ?",
            [$profileId, ...$titles->binds, $limit, $offset],
        );
    }

    /** Gives one title's history, of every profile, to another one as well. */
    public function copy(int $fromTitleId, int $toTitleId): void
    {
        $table = $this->table('watch_history');

        $this->execute(
            "INSERT INTO {$table} (profile_id, title_id, started_at, ended_at, completed, target)
             SELECT profile_id, ?, started_at, ended_at, completed, target FROM {$table} WHERE title_id = ?",
            [$toTitleId, $fromTitleId],
        );
    }

    /** Removes every profile's history of a title, after it was copied elsewhere. */
    public function forgetTitle(int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table('watch_history') . ' WHERE title_id = ?', [$titleId]);
    }
}
