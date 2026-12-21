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
     */
    public function replace(int $profileId, array $suggestions, DateTimeInterface $builtAt): void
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
                'INSERT INTO ' . $this->table('discovery_builds') . ' (profile_id, built_at) VALUES (?, ?) ON CONFLICT (profile_id) DO UPDATE SET built_at = excluded.built_at',
                [$profileId, $at],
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

    public function built(int $profileId): bool
    {
        return $this->rows('SELECT 1 AS found FROM ' . $this->table('discovery_builds') . ' WHERE profile_id = ?', [$profileId]) !== [];
    }

    /**
     * Takes up to $wanted of today's requests; counted and taken in one statement, so that two
     * builds cannot both take the last ones.
     *
     * @return int how many were taken
     */
    public function take(int $profileId, string $day, int $wanted, int $perDay): int
    {
        if ($wanted < 1) {
            return 0;
        }

        $table = $this->table('discovery_budget');
        $this->execute(
            "INSERT INTO {$table} (profile_id, day, used) VALUES (?, ?, 0)
             ON CONFLICT (profile_id) DO UPDATE SET day = excluded.day, used = CASE WHEN {$table}.day = excluded.day THEN {$table}.used ELSE 0 END",
            [$profileId, $day],
        );
        $before = (int) ($this->rows("SELECT used FROM {$table} WHERE profile_id = ?", [$profileId])[0]['used'] ?? 0);
        $this->execute("UPDATE {$table} SET used = MIN(?, used + ?) WHERE profile_id = ?", [$perDay, $wanted, $profileId]);
        $after = (int) ($this->rows("SELECT used FROM {$table} WHERE profile_id = ?", [$profileId])[0]['used'] ?? 0);

        return max(0, $after - $before);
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
