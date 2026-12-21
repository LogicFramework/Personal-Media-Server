<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use DateTimeInterface;

/**
 * The title_marks, person_marks and wanted_titles tables. Every method but wantedByAll() is
 * limited to one profile.
 */
class MarkRepository extends Repository
{
    /** A new mark replaces the earlier one; the time of the first stays. */
    public function setTitle(int $profileId, string $kind, int $tmdbId, string $mark, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('title_marks') . ' (profile_id, kind, tmdb_id, mark, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (profile_id, kind, tmdb_id) DO UPDATE SET mark = excluded.mark, updated_at = excluded.updated_at',
            [$profileId, $kind, $tmdbId, $mark, $this->timestamp($at), $this->timestamp($at)],
        );
    }

    public function clearTitle(int $profileId, string $kind, int $tmdbId): void
    {
        $this->execute('DELETE FROM ' . $this->table('title_marks') . ' WHERE profile_id = ? AND kind = ? AND tmdb_id = ?', [$profileId, $kind, $tmdbId]);
    }

    public function setPerson(int $profileId, int $tmdbId, string $mark, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('person_marks') . ' (profile_id, tmdb_id, mark, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (profile_id, tmdb_id) DO UPDATE SET mark = excluded.mark, updated_at = excluded.updated_at',
            [$profileId, $tmdbId, $mark, $this->timestamp($at), $this->timestamp($at)],
        );
    }

    public function clearPerson(int $profileId, int $tmdbId): void
    {
        $this->execute('DELETE FROM ' . $this->table('person_marks') . ' WHERE profile_id = ? AND tmdb_id = ?', [$profileId, $tmdbId]);
    }

    /** @return list<array{kind: string, tmdb_id: int, mark: string, updated_at: string}> */
    public function titles(int $profileId): array
    {
        return array_map(static fn (array $row): array => [
            'kind'       => (string) $row['kind'],
            'tmdb_id'    => (int) $row['tmdb_id'],
            'mark'       => (string) $row['mark'],
            'updated_at' => (string) $row['updated_at'],
        ], $this->rows(
            'SELECT kind, tmdb_id, mark, updated_at FROM ' . $this->table('title_marks') . ' WHERE profile_id = ? ORDER BY updated_at DESC, kind, tmdb_id',
            [$profileId],
        ));
    }

    /** @return list<array{tmdb_id: int, mark: string, updated_at: string}> */
    public function people(int $profileId): array
    {
        return array_map(static fn (array $row): array => [
            'tmdb_id'    => (int) $row['tmdb_id'],
            'mark'       => (string) $row['mark'],
            'updated_at' => (string) $row['updated_at'],
        ], $this->rows(
            'SELECT tmdb_id, mark, updated_at FROM ' . $this->table('person_marks') . ' WHERE profile_id = ? ORDER BY updated_at DESC, tmdb_id',
            [$profileId],
        ));
    }

    public function titleMark(int $profileId, string $kind, int $tmdbId): ?string
    {
        $row = $this->rows(
            'SELECT mark FROM ' . $this->table('title_marks') . ' WHERE profile_id = ? AND kind = ? AND tmdb_id = ?',
            [$profileId, $kind, $tmdbId],
        )[0] ?? null;

        return $row === null ? null : (string) $row['mark'];
    }

    public function personMark(int $profileId, int $tmdbId): ?string
    {
        $row = $this->rows(
            'SELECT mark FROM ' . $this->table('person_marks') . ' WHERE profile_id = ? AND tmdb_id = ?',
            [$profileId, $tmdbId],
        )[0] ?? null;

        return $row === null ? null : (string) $row['mark'];
    }

    /** Wanting what is wanted already keeps the time it was wanted first. */
    public function want(int $profileId, string $kind, int $tmdbId, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('wanted_titles') . ' (profile_id, kind, tmdb_id, created_at) VALUES (?, ?, ?, ?)
             ON CONFLICT (profile_id, kind, tmdb_id) DO NOTHING',
            [$profileId, $kind, $tmdbId, $this->timestamp($at)],
        );
    }

    public function unwant(int $profileId, string $kind, int $tmdbId): void
    {
        $this->execute('DELETE FROM ' . $this->table('wanted_titles') . ' WHERE profile_id = ? AND kind = ? AND tmdb_id = ?', [$profileId, $kind, $tmdbId]);
    }

    /** @return list<array{kind: string, tmdb_id: int, created_at: string}> newest first */
    public function wanted(int $profileId): array
    {
        return array_map(static fn (array $row): array => [
            'kind'       => (string) $row['kind'],
            'tmdb_id'    => (int) $row['tmdb_id'],
            'created_at' => (string) $row['created_at'],
        ], $this->rows(
            'SELECT kind, tmdb_id, created_at FROM ' . $this->table('wanted_titles') . ' WHERE profile_id = ? ORDER BY created_at DESC, kind DESC, tmdb_id DESC',
            [$profileId],
        ));
    }

    /** Whether the profile marked a title or person, or wanted one, after this moment. */
    public function changedSince(int $profileId, DateTimeInterface $since): bool
    {
        $at = $this->timestamp($since);

        return $this->rows(
            'SELECT 1 AS changed FROM ' . $this->table('title_marks') . ' WHERE profile_id = ? AND updated_at > ?
             UNION SELECT 1 FROM ' . $this->table('person_marks') . ' WHERE profile_id = ? AND updated_at > ?
             UNION SELECT 1 FROM ' . $this->table('wanted_titles') . ' WHERE profile_id = ? AND created_at > ?',
            [$profileId, $at, $profileId, $at, $profileId, $at],
        ) !== [];
    }

    /** @return list<int> profiles that marked a title or person, or wanted one, at or after this moment */
    public function activeSince(DateTimeInterface $since): array
    {
        $at = $this->timestamp($since);

        return array_map('intval', array_column($this->rows(
            'SELECT profile_id FROM ' . $this->table('title_marks') . ' WHERE updated_at >= ?
             UNION SELECT profile_id FROM ' . $this->table('person_marks') . ' WHERE updated_at >= ?
             UNION SELECT profile_id FROM ' . $this->table('wanted_titles') . ' WHERE created_at >= ?',
            [$at, $at, $at],
        ), 'profile_id'));
    }

    /** @return list<array{kind: string, tmdb_id: int, profiles: int}> the most wanted first */
    public function wantedByAll(): array
    {
        return array_map(static fn (array $row): array => [
            'kind'     => (string) $row['kind'],
            'tmdb_id'  => (int) $row['tmdb_id'],
            'profiles' => (int) $row['profiles'],
        ], $this->rows(
            'SELECT kind, tmdb_id, COUNT(*) AS profiles, MAX(created_at) AS latest FROM ' . $this->table('wanted_titles') . '
             GROUP BY kind, tmdb_id ORDER BY profiles DESC, latest DESC, kind, tmdb_id',
            [],
        ));
    }
}
