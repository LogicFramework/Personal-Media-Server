<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\WatchState;
use Throwable;

/**
 * The playback_progress table. Every method but copy() and forgetTitle() is
 * limited to one profile.
 */
class ProgressRepository extends Repository
{
    /**
     * Runs the work in one transaction in which no other change to this
     * profile's activity happens; any exception rolls all of it back.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function transaction(int $profileId, Closure $work): mixed
    {
        $this->db->transException(true)->transBegin();

        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0 && $this->db->transRollback()) {
                // Once per level of nesting.
            }

            $this->db->resetTransStatus();

            throw $e;
        } finally {
            $this->db->transException(false);
        }
    }

    /**
     * @return array<int, Progress> everything the profile has progress on, by title id
     */
    public function all(int $profileId): array
    {
        return $this->map($this->rows(
            'SELECT * FROM ' . $this->table('playback_progress') . ' WHERE profile_id = ?',
            [$profileId],
        ));
    }

    /** Whether the profile played anything after this moment. */
    public function playedSince(int $profileId, DateTimeInterface $since): bool
    {
        return $this->rows(
            'SELECT 1 AS played FROM ' . $this->table('playback_progress') . ' WHERE profile_id = ? AND last_played_at > ? LIMIT 1',
            [$profileId, $this->timestamp($since)],
        ) !== [];
    }

    /** @return list<int> profiles that played anything at or after this moment */
    public function activeSince(DateTimeInterface $since): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT DISTINCT profile_id FROM ' . $this->table('playback_progress') . ' WHERE last_played_at >= ?',
            [$this->timestamp($since)],
        ), 'profile_id'));
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, Progress> by title id
     */
    public function of(int $profileId, array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        return $this->map($this->rows(
            'SELECT * FROM ' . $this->table('playback_progress') . ' WHERE profile_id = ? AND title_id IN ?',
            [$profileId, $titleIds],
        ));
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, int> the media file last played of each title that names one
     */
    public function filesOf(int $profileId, array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT title_id, media_file_id FROM ' . $this->table('playback_progress') . '
             WHERE profile_id = ? AND title_id IN ? AND media_file_id IS NOT NULL',
            [$profileId, $titleIds],
        );

        return array_map(intval(...), array_column($rows, 'media_file_id', 'title_id'));
    }

    /**
     * @param int|null $mediaFileId null keeps the file already stored
     */
    public function save(int $profileId, int $titleId, Progress $progress, ?int $mediaFileId = null): void
    {
        $table = $this->table('playback_progress');

        $this->execute(
            "INSERT INTO {$table} AS p
                 (profile_id, title_id, media_file_id, position_ms, duration_ms, state, play_count, last_played_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (profile_id, title_id) DO UPDATE SET
                 media_file_id = COALESCE(excluded.media_file_id, p.media_file_id), position_ms = excluded.position_ms,
                 duration_ms = excluded.duration_ms, state = excluded.state, play_count = excluded.play_count,
                 last_played_at = excluded.last_played_at, updated_at = now()",
            [
                $profileId,
                $titleId,
                $mediaFileId,
                $progress->positionMs,
                $progress->durationMs,
                $progress->state->value,
                $progress->playCount,
                $this->timestamp($progress->lastPlayedAt),
            ],
        );
    }

    /**
     * @param list<int> $titleIds
     */
    public function delete(int $profileId, array $titleIds): void
    {
        if ($titleIds !== []) {
            $this->execute(
                'DELETE FROM ' . $this->table('playback_progress') . ' WHERE profile_id = ? AND title_id IN ?',
                [$profileId, $titleIds],
            );
        }
    }

    /**
     * Leaves what the profile has of these movies and episodes out of
     * "Continue watching", until one is played again.
     *
     * @param list<int> $titleIds
     */
    public function hide(int $profileId, array $titleIds): void
    {
        $this->mark($profileId, $titleIds, 1);
    }

    /**
     * @param list<int> $titleIds
     */
    public function unhide(int $profileId, array $titleIds): void
    {
        $this->mark($profileId, $titleIds, 0);
    }

    /**
     * @return array<int, true> the titles whose progress is left out, by title id
     */
    public function hidden(int $profileId): array
    {
        $rows = $this->rows(
            'SELECT title_id FROM ' . $this->table('playback_progress') . ' WHERE profile_id = ? AND continue_hidden = 1',
            [$profileId],
        );

        return array_fill_keys(array_map(intval(...), array_column($rows, 'title_id')), true);
    }

    /**
     * Gives one title's progress, of every profile, to another one. Where a
     * profile has progress on both, the later activity wins and the plays add up.
     */
    public function copy(int $fromTitleId, int $toTitleId): void
    {
        $table = $this->table('playback_progress');
        $sets  = array_map(
            static fn (string $column): string => "{$column} = CASE WHEN excluded.last_played_at > p.last_played_at
                THEN excluded.{$column} ELSE p.{$column} END",
            ['media_file_id', 'position_ms', 'duration_ms', 'state', 'last_played_at', 'continue_hidden'],
        );

        $this->execute(
            "INSERT INTO {$table} AS p
                 (profile_id, title_id, media_file_id, position_ms, duration_ms, state, play_count, last_played_at, created_at, continue_hidden)
             SELECT profile_id, ?, media_file_id, position_ms, duration_ms, state, play_count, last_played_at, created_at, continue_hidden
             FROM {$table} WHERE title_id = ?
             ON CONFLICT (profile_id, title_id) DO UPDATE SET
                 " . implode(', ', $sets) . ', play_count = p.play_count + excluded.play_count, updated_at = now()',
            [$toTitleId, $fromTitleId],
        );
    }

    /** Removes every profile's progress on a title, after it was copied elsewhere. */
    public function forgetTitle(int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table('playback_progress') . ' WHERE title_id = ?', [$titleId]);
    }

    /**
     * @param list<int> $titleIds
     */
    private function mark(int $profileId, array $titleIds, int $hidden): void
    {
        if ($titleIds !== []) {
            $this->execute(
                'UPDATE ' . $this->table('playback_progress') . ' SET continue_hidden = ? WHERE profile_id = ? AND title_id IN ?',
                [$hidden, $profileId, $titleIds],
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, Progress>
     */
    private function map(array $rows): array
    {
        $progress = [];

        foreach ($rows as $row) {
            $progress[(int) $row['title_id']] = new Progress(
                WatchState::from($row['state']),
                (int) $row['position_ms'],
                $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
                (int) $row['play_count'],
                new DateTimeImmutable($row['last_played_at']),
            );
        }

        return $progress;
    }
}
