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
            'INSERT INTO ' . $this->table('watch_history') . ' (profile_id, started_at, ended_at, completed, target, ' . self::KEPT . ')
             SELECT ?, ?, ?, ?, ?, ' . $this->kept() . ' WHERE t.id = ?',
            [$profileId, $this->timestamp($at), $this->timestamp($at), $completed, $target, $titleId],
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

    /**
     * Viewings between two times, by the movie or show they were of (an episode counts for its
     * show), of one profile or of everyone. A viewing lasts from its first report to its last.
     * Viewings of a deleted title count under the names it had (`title_id` is then null).
     *
     * @param string $from inclusive, `Y-m-d H:i:s` UTC
     * @param string $to   exclusive
     *
     * @return list<array{title_id: int, kind: string, name: string, viewings: int, seconds: float, completed: int, cast: int}>
     */
    public function totalsByTitle(?int $profileId, string $from, string $to): array
    {
        [$where, $binds] = $this->scope($profileId, $from, $to);
        $titles          = $this->table('titles');

        return array_map(static fn (array $row): array => [
            'title_id'  => (int) $row['group_id'],
            'kind'      => (string) $row['kind'],
            'name'      => (string) $row['name'],
            'viewings'  => (int) $row['viewings'],
            'seconds'   => (float) $row['seconds'],
            'completed' => (int) $row['completed'],
            'cast'      => (int) $row['cast'],
        ], $this->rows(
            "SELECT CASE WHEN t.id IS NULL THEN h.top_id ELSE COALESCE(sh.id, t.id) END AS group_id,
                    CASE WHEN t.id IS NULL THEN h.top_kind ELSE COALESCE(sh.kind, t.kind) END AS kind,
                    CASE WHEN t.id IS NULL THEN h.top_name ELSE COALESCE(sh.name, t.name) END AS name,
                    count(*) AS viewings, sum({$this->seconds()}) AS seconds, sum(h.completed) AS completed,
                    sum(CASE WHEN h.target = 'cast' THEN 1 ELSE 0 END) AS cast
             FROM {$this->table('watch_history')} AS h
             LEFT JOIN {$titles} AS t ON t.id = h.title_id
             LEFT JOIN {$titles} AS se ON se.id = t.parent_id AND t.kind = 'episode'
             LEFT JOIN {$titles} AS sh ON sh.id = se.parent_id
             WHERE {$where} AND (t.id IS NOT NULL OR h.top_id IS NOT NULL)
             GROUP BY group_id",
            $binds,
        ));
    }

    /**
     * Viewings by month (UTC) from a time on, of one profile or of everyone.
     *
     * @return array<string, array{viewings: int, seconds: float, cast: int}> by `YYYY-MM`
     */
    public function totalsByMonth(?int $profileId, string $from, string $to): array
    {
        [$where, $binds] = $this->scope($profileId, $from, $to);
        $found           = [];

        foreach (
            $this->rows(
                "SELECT substr(h.ended_at, 1, 7) AS month, count(*) AS viewings, sum({$this->seconds()}) AS seconds,
                    sum(CASE WHEN h.target = 'cast' THEN 1 ELSE 0 END) AS cast
             FROM {$this->table('watch_history')} AS h WHERE {$where} GROUP BY month",
                $binds,
            ) as $row
        ) {
            $found[(string) $row['month']] = ['viewings' => (int) $row['viewings'], 'seconds' => (float) $row['seconds'], 'cast' => (int) $row['cast']];
        }

        return $found;
    }

    /**
     * Viewings between two times by profile, of everyone.
     *
     * @return list<array{profile_id: int, name: string, viewings: int, seconds: float}> most time first
     */
    public function totalsByProfile(string $from, string $to): array
    {
        [$where, $binds] = $this->scope(null, $from, $to);

        return array_map(static fn (array $row): array => [
            'profile_id' => (int) $row['profile_id'],
            'name'       => (string) $row['name'],
            'viewings'   => (int) $row['viewings'],
            'seconds'    => (float) $row['seconds'],
        ], $this->rows(
            "SELECT h.profile_id, p.name, count(*) AS viewings, sum({$this->seconds()}) AS seconds
             FROM {$this->table('watch_history')} AS h JOIN {$this->table('profiles')} AS p ON p.id = h.profile_id
             WHERE {$where} GROUP BY h.profile_id, p.name ORDER BY seconds DESC, p.name",
            $binds,
        ));
    }

    /** The year of the first viewing of one profile or of everyone, or null. */
    public function firstYear(?int $profileId): ?int
    {
        $row = $this->rows(
            'SELECT min(ended_at) AS first FROM ' . $this->table('watch_history') . ($profileId === null ? '' : ' WHERE profile_id = ?'),
            $profileId === null ? [] : [$profileId],
        )[0] ?? null;

        return $row === null || $row['first'] === null ? null : (int) substr((string) $row['first'], 0, 4);
    }

    /**
     * The columns a viewing keeps of its title: the title, and the movie or show it counts for
     * with the episode's numbers, which stay when the title is deleted.
     */
    private const KEPT = 'title_id, top_id, top_kind, top_name, season_number, episode_number';

    /** Selects KEPT for the title `t`; the caller adds the WHERE on `t.id`. */
    private function kept(): string
    {
        $titles = $this->table('titles');

        return "t.id, COALESCE(sh.id, t.id), COALESCE(sh.kind, t.kind), COALESCE(sh.name, t.name),
                CASE WHEN t.kind = 'episode' THEN t.season_number END, CASE WHEN t.kind = 'episode' THEN t.episode_number END
             FROM {$titles} AS t
             LEFT JOIN {$titles} AS se ON se.id = t.parent_id AND t.kind = 'episode'
             LEFT JOIN {$titles} AS sh ON sh.id = se.parent_id";
    }

    /** The length of a viewing in seconds, never below zero. */
    private function seconds(): string
    {
        return 'max(0, (julianday(h.ended_at) - julianday(h.started_at)) * 86400)';
    }

    /**
     * @return array{string, list<int|string>}
     */
    private function scope(?int $profileId, string $from, string $to): array
    {
        // The bounds are compared as text: every time is stored in UTC with the same layout.
        return $profileId === null
            ? ['h.ended_at >= ? AND h.ended_at < ?', [$from, $to]]
            : ['h.profile_id = ? AND h.ended_at >= ? AND h.ended_at < ?', [$profileId, $from, $to]];
    }

    /** Gives one title's history, of every profile, to another one as well. */
    public function copy(int $fromTitleId, int $toTitleId): void
    {
        $table = $this->table('watch_history');

        $this->execute(
            "INSERT INTO {$table} (profile_id, started_at, ended_at, completed, target, " . self::KEPT . ")
             SELECT h.profile_id, h.started_at, h.ended_at, h.completed, h.target, {$this->kept()}
             JOIN {$table} AS h ON h.title_id = ? WHERE t.id = ?",
            [$fromTitleId, $toTitleId],
        );
    }

    /** Removes every profile's history of a title, after it was copied elsewhere. */
    public function forgetTitle(int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table('watch_history') . ' WHERE title_id = ?', [$titleId]);
    }
}
