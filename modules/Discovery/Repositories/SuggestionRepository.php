<?php

declare(strict_types=1);

namespace Modules\Discovery\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateTimeInterface;
use Modules\Discovery\Services\Rules\Suggestion;

/**
 * The suggestions, discovery_builds and discovery_budget tables, one profile at a time.
 */
class SuggestionRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Replaces the profile's suggestions with those of a new build.
     *
     * @param list<Suggestion> $suggestions
     * @param string           $ageLimit    the age limit it was built with (AgeGate::key())
     */
    public function replace(int $profileId, array $suggestions, DateTimeInterface $builtAt, string $ageLimit): void
    {
        $at = $builtAt->format('Y-m-d H:i:sP');
        $this->db->transException(true)->transBegin();

        try {
            $this->execute('DELETE FROM ' . $this->table('suggestions') . ' WHERE profile_id = ?', [$profileId]);

            foreach ($suggestions as $s) {
                $this->execute(
                    'INSERT INTO ' . $this->table('suggestions') . ' (profile_id, kind, tmdb_id, score, parts, first_reason, reasons, built_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$profileId, $s->kind, $s->tmdbId, $s->score, json_encode($s->parts, JSON_THROW_ON_ERROR), $s->first->value, json_encode($s->reasons, JSON_THROW_ON_ERROR), $at],
                );
            }

            $this->execute(
                'INSERT INTO ' . $this->table('discovery_builds') . ' (profile_id, built_at, age_limit) VALUES (?, ?, ?)
                 ON CONFLICT (profile_id) DO UPDATE SET built_at = excluded.built_at, age_limit = excluded.age_limit',
                [$profileId, $at, $ageLimit],
            );
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        } finally {
            $this->db->transException(false);
        }
    }

    /**
     * @return list<array{kind: string, tmdb_id: int, score: float, parts: string, first_reason: string, reasons: string}> the highest first
     */
    public function of(int $profileId, ?string $kind = null): array
    {
        $binds = [$profileId];
        $where = '';

        if ($kind !== null) {
            $where   = ' AND kind = ?';
            $binds[] = $kind;
        }

        return array_map(static fn (array $row): array => [
            'kind'         => (string) $row['kind'],
            'tmdb_id'      => (int) $row['tmdb_id'],
            'score'        => (float) $row['score'],
            'parts'        => (string) $row['parts'],
            'first_reason' => (string) $row['first_reason'],
            'reasons'      => (string) $row['reasons'],
        ], $this->rows(
            'SELECT kind, tmdb_id, score, parts, first_reason, reasons FROM ' . $this->table('suggestions') . " WHERE profile_id = ?{$where} ORDER BY score DESC, kind, tmdb_id",
            $binds,
        ));
    }

    public function has(int $profileId, string $kind, int $tmdbId): bool
    {
        return $this->rows('SELECT 1 AS found FROM ' . $this->table('suggestions') . ' WHERE profile_id = ? AND kind = ? AND tmdb_id = ?', [$profileId, $kind, $tmdbId]) !== [];
    }

    /** Whether the profile has a list built with this age limit. */
    public function built(int $profileId, string $ageLimit): bool
    {
        return $this->rows('SELECT 1 AS found FROM ' . $this->table('discovery_builds') . ' WHERE profile_id = ? AND age_limit = ?', [$profileId, $ageLimit]) !== [];
    }

    /** How many TMDB requests the profile's builds asked for on this day. */
    public function used(int $profileId, string $day): int
    {
        return (int) ($this->rows('SELECT used FROM ' . $this->table('discovery_budget') . ' WHERE profile_id = ? AND day = ?', [$profileId, $day])[0]['used'] ?? 0);
    }

    /** Counts requests asked for on this day; a new day starts from zero. */
    public function addUsed(int $profileId, string $day, int $count): void
    {
        $table = $this->table('discovery_budget');
        $this->execute(
            "INSERT INTO {$table} (profile_id, day, used) VALUES (?, ?, ?)
             ON CONFLICT (profile_id) DO UPDATE SET used = CASE WHEN {$table}.day = excluded.day THEN {$table}.used + excluded.used ELSE excluded.used END, day = excluded.day",
            [$profileId, $day, $count],
        );
    }

    private function table(string $name): string
    {
        return $this->db->prefixTable($name);
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $binds): array
    {
        $result = $this->db->query($sql, $binds);

        if (! is_object($result)) {
            throw new DatabaseException('Discovery query failed.');
        }

        return $result->getResultArray();
    }

    /** @param list<mixed> $binds */
    private function execute(string $sql, array $binds): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Discovery query failed.');
        }
    }
}
