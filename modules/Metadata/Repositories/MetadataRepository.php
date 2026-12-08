<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

use App\Database\Writes;
use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateTimeInterface;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\Genre;
use Throwable;

/**
 * The title_matches, genres, title_genres, people and credits tables.
 */
class MetadataRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Runs the work in one transaction; any exception rolls all of it back. The
     * connection is the shared one, so catalog writes are part of it.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function transaction(Closure $work): mixed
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
     * @param list<array<string, mixed>> $candidates
     */
    public function saveMatch(
        int $titleId,
        string $status,
        ?string $reason,
        ?float $confidence,
        array $candidates,
        DateTimeInterface $fetchedAt,
    ): void {
        $this->execute(
            'INSERT INTO ' . $this->table('title_matches') . ' (title_id, status, reason, confidence, candidates, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (title_id) DO UPDATE SET status = excluded.status, reason = excluded.reason,
                 confidence = excluded.confidence, candidates = excluded.candidates, fetched_at = excluded.fetched_at',
            [
                $titleId, $status, $reason, $confidence,
                json_encode($candidates, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $this->time($fetchedAt),
            ],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, array{status: string, reason: string|null, confidence: float|null, candidates: list<array<string, mixed>>}>
     */
    public function matches(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        $found = [];

        foreach ($this->rows('SELECT * FROM ' . $this->table('title_matches') . ' WHERE title_id IN ?', [$titleIds]) as $row) {
            $candidates = json_decode((string) $row['candidates'], true);

            $found[(int) $row['title_id']] = [
                'status'     => $row['status'],
                'reason'     => $row['reason'],
                'confidence' => $row['confidence'] === null ? null : (float) $row['confidence'],
                'candidates' => is_array($candidates) ? array_values($candidates) : [],
            ];
        }

        return $found;
    }

    /**
     * @param list<Genre> $genres
     */
    public function replaceGenres(int $titleId, array $genres, DateTimeInterface $fetchedAt): void
    {
        $this->execute('DELETE FROM ' . $this->table('title_genres') . ' WHERE title_id = ?', [$titleId]);

        foreach ($genres as $genre) {
            $this->execute(
                'INSERT INTO ' . $this->table('genres') . ' (tmdb_id, name, fetched_at) VALUES (?, ?, ?)
                 ON CONFLICT (tmdb_id) DO UPDATE SET name = excluded.name, fetched_at = excluded.fetched_at',
                [$genre->id, $genre->name, $this->time($fetchedAt)],
            );
            $id = $this->rows('SELECT id FROM ' . $this->table('genres') . ' WHERE tmdb_id = ?', [$genre->id])[0]['id'];

            $this->execute(
                'INSERT INTO ' . $this->table('title_genres') . ' (title_id, genre_id) VALUES (?, ?) ON CONFLICT DO NOTHING',
                [$titleId, (int) $id],
            );
        }
    }

    /**
     * @param list<Credit> $credits
     */
    public function replaceCredits(int $titleId, array $credits, DateTimeInterface $fetchedAt): void
    {
        $this->execute('DELETE FROM ' . $this->table('credits') . ' WHERE title_id = ?', [$titleId]);

        foreach ($credits as $credit) {
            $this->execute(
                'INSERT INTO ' . $this->table('people') . ' (tmdb_id, name, fetched_at) VALUES (?, ?, ?)
                 ON CONFLICT (tmdb_id) DO UPDATE SET name = excluded.name, fetched_at = excluded.fetched_at',
                [$credit->personId, $credit->name, $this->time($fetchedAt)],
            );
            $person = $this->rows('SELECT id FROM ' . $this->table('people') . ' WHERE tmdb_id = ?', [$credit->personId])[0]['id'];

            $this->execute(
                'INSERT INTO ' . $this->table('credits') . ' (title_id, person_id, role, character_name, position)
                 VALUES (?, ?, ?, ?, ?)',
                [$titleId, (int) $person, $credit->role->value, $credit->characterName, $credit->position],
            );
        }
    }

    /**
     * Removes what was stored about these titles beside the titles themselves.
     *
     * @param list<int> $titleIds
     */
    public function removeOfTitles(array $titleIds): void
    {
        if ($titleIds === []) {
            return;
        }

        foreach (['title_matches', 'title_genres', 'credits'] as $table) {
            $this->execute('DELETE FROM ' . $this->table($table) . ' WHERE title_id IN ?', [$titleIds]);
        }
    }

    /**
     * Deletes search results, genres and people fetched longer ago than this.
     *
     * @return list<int> ids of the titles whose search results went
     */
    public function removeFetchedBefore(int $days): array
    {
        $old    = 'fetched_at < now() - make_interval(days => ?)';
        $titles = array_map(static fn (mixed $id): array => ['title_id' => $id], Writes::delete($this->db, $this->table('title_matches'), $old, [$days], 'title_id'));

        foreach (['genres', 'people'] as $table) {
            $this->execute('DELETE FROM ' . $this->table($table) . " WHERE {$old}", [$days]);
        }

        return array_map('intval', array_column($titles, 'title_id'));
    }

    /** Genres and people that no title refers to any more. */
    public function removeUnused(): void
    {
        $this->execute(
            'DELETE FROM ' . $this->table('genres') . ' AS g
             WHERE NOT EXISTS (SELECT 1 FROM ' . $this->table('title_genres') . ' AS t WHERE t.genre_id = g.id)',
            [],
        );
        $this->execute(
            'DELETE FROM ' . $this->table('people') . ' AS p
             WHERE NOT EXISTS (SELECT 1 FROM ' . $this->table('credits') . ' AS c WHERE c.person_id = p.id)',
            [],
        );
    }

    private function time(DateTimeInterface $time): string
    {
        return $time->format('Y-m-d H:i:sP');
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

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if (! is_object($result)) {
            throw new DatabaseException('Metadata query failed.');
        }

        return $result->getResultArray();
    }

    /**
     * @param list<mixed> $binds
     */
    private function execute(string $sql, array $binds): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Metadata query failed.');
        }
    }
}
