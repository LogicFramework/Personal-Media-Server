<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

use App\Database\Writes;
use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateTimeInterface;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\FilmographyEntry;
use Modules\Metadata\Data\PersonDetails;
use Modules\Metadata\Data\TitleExtras;
use Modules\Metadata\Data\Genre;
use Throwable;

/**
 * The title_matches, genres, title_genres, people and credits tables.
 */
class MetadataRepository
{
    /**
     * The shape of the filmography savePerson() writes. 2: with the billing position of a movie
     * credit, and its rows kept as candidate records. An older one counts as missing.
     */
    public const FILMOGRAPHY_VERSION = 2;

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
     *
     * @return array<int, string|null> the photograph TMDB has of each credited person, by the id of the person here
     */
    public function replaceCredits(int $titleId, array $credits, DateTimeInterface $fetchedAt): array
    {
        $this->execute('DELETE FROM ' . $this->table('credits') . ' WHERE title_id = ?', [$titleId]);
        $photos = [];

        foreach ($credits as $credit) {
            $this->execute(
                'INSERT INTO ' . $this->table('people') . ' (tmdb_id, name, fetched_at, profile_path) VALUES (?, ?, ?, ?)
                 ON CONFLICT (tmdb_id) DO UPDATE SET name = excluded.name, fetched_at = excluded.fetched_at, profile_path = excluded.profile_path',
                [$credit->personId, $credit->name, $this->time($fetchedAt), $credit->profilePath],
            );
            $person                = $this->rows('SELECT id FROM ' . $this->table('people') . ' WHERE tmdb_id = ?', [$credit->personId])[0]['id'];
            $photos[(int) $person] = $credit->profilePath;

            $this->execute(
                'INSERT INTO ' . $this->table('credits') . ' (title_id, person_id, role, character_name, position)
                 VALUES (?, ?, ?, ?, ?)',
                [$titleId, (int) $person, $credit->role->value, $credit->characterName, $credit->position],
            );
        }

        return $photos;
    }

    /**
     * What else the answer about a movie or show said, replacing what was kept of it.
     */
    public function saveExtras(int $titleId, TitleExtras $extras, DateTimeInterface $fetchedAt): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('title_extras') . ' (title_id, tagline, status, original_language, origin_country, imdb_id, network, next_air_date, trailer_key, fetched_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (title_id) DO UPDATE SET tagline = excluded.tagline, status = excluded.status,
                 original_language = excluded.original_language, origin_country = excluded.origin_country, imdb_id = excluded.imdb_id,
                 network = excluded.network, next_air_date = excluded.next_air_date, trailer_key = excluded.trailer_key, fetched_at = excluded.fetched_at',
            [
                $titleId, $extras->tagline, $extras->status, $extras->originalLanguage, $extras->originCountry, $extras->imdbId,
                $extras->network, $extras->nextAirDate, $extras->trailerKey, $this->time($fetchedAt),
            ],
        );
        $this->execute('DELETE FROM ' . $this->table('title_recommendations') . ' WHERE title_id = ?', [$titleId]);

        foreach ($extras->recommendations as $position => $tmdbId) {
            $this->execute(
                'INSERT INTO ' . $this->table('title_recommendations') . ' (title_id, tmdb_id, position) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
                [$titleId, $tmdbId, $position],
            );
        }

        $this->replaceTranslations($titleId, $extras->translations);
        $this->saveCandidates($extras->candidates, $fetchedAt);
    }

    /** Forgets what saveExtras() kept of a title. */
    public function removeExtras(int $titleId): void
    {
        foreach (['title_extras', 'title_recommendations', 'title_translations'] as $table) {
            $this->execute('DELETE FROM ' . $this->table($table) . ' WHERE title_id = ?', [$titleId]);
        }
    }

    /**
     * @param array<string, array{name?: string|null, overview?: string|null, tagline?: string|null}> $translations by language; none removes them
     */
    public function replaceTranslations(int $titleId, array $translations): void
    {
        $this->execute('DELETE FROM ' . $this->table('title_translations') . ' WHERE title_id = ?', [$titleId]);

        foreach ($translations as $locale => $texts) {
            $this->execute(
                'INSERT INTO ' . $this->table('title_translations') . ' (title_id, locale, name, overview, tagline) VALUES (?, ?, ?, ?, ?)',
                [$titleId, $locale, $texts['name'] ?? null, $texts['overview'] ?? null, $texts['tagline'] ?? null],
            );
        }
    }

    /**
     * People whose own record is wanted: never asked for, or asked longer ago than this.
     *
     * @return array{id: int, tmdb_id: int}|null
     */
    public function personToFetch(int $personId, int $refreshAfterDays): ?array
    {
        $row = $this->rows(
            'SELECT id, tmdb_id FROM ' . $this->table('people') . '
             WHERE id = ? AND (details_fetched_at IS NULL OR details_fetched_at < days_ago(?) OR filmography_version < ' . self::FILMOGRAPHY_VERSION . ')
               AND (details_attempted_at IS NULL OR details_attempted_at < hours_ago(6))',
            [$personId, $refreshAfterDays],
        )[0] ?? null;

        return $row === null ? null : ['id' => (int) $row['id'], 'tmdb_id' => (int) $row['tmdb_id']];
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return array<int, string> names of the people the server knows, by TMDB id
     */
    public function personNames(array $tmdbIds): array
    {
        $names = [];

        foreach ($tmdbIds === [] ? [] : $this->rows('SELECT tmdb_id, name FROM ' . $this->table('people') . ' WHERE tmdb_id IN ?', [$tmdbIds]) as $row) {
            $names[(int) $row['tmdb_id']] = (string) $row['name'];
        }

        return $names;
    }

    /** The person row of a TMDB person id, or null. */
    public function personOfRecord(int $tmdbId): ?int
    {
        $row = $this->rows('SELECT id FROM ' . $this->table('people') . ' WHERE tmdb_id = ?', [$tmdbId])[0] ?? null;

        return $row === null ? null : (int) $row['id'];
    }

    /** Notes that a person was asked about, whatever the answer. */
    public function personAttempted(int $personId): void
    {
        $this->execute('UPDATE ' . $this->table('people') . ' SET details_attempted_at = now() WHERE id = ?', [$personId]);
    }

    public function savePerson(int $personId, PersonDetails $person): void
    {
        $this->execute(
            'UPDATE ' . $this->table('people') . ' SET name = ?, profile_path = ?, biographies = ?, birthday = ?, deathday = ?, place_of_birth = ?,
                 imdb_id = ?, filmography = ?, filmography_version = ' . self::FILMOGRAPHY_VERSION . ', details_fetched_at = ?, details_attempted_at = now(), fetched_at = ? WHERE id = ?',
            [
                $person->name, $person->profilePath,
                json_encode($person->biographies, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT),
                $person->birthday, $person->deathday, $person->placeOfBirth, $person->imdbId,
                json_encode(
                    array_map(static fn (FilmographyEntry $entry): array => $entry->toArray(), $person->filmography),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                ),
                $this->time($person->fetchedAt), $this->time($person->fetchedAt), $personId,
            ],
        );
        $this->saveCandidates(
            array_values(array_filter(array_map(static fn (FilmographyEntry $entry): ?CandidateRecord => $entry->record, $person->filmography))),
            $person->fetchedAt,
        );
    }

    /**
     * Keeps what a list row says about titles the server may not have. A row never replaces what
     * only a title's own record says (its IMDb id, when that record was fetched).
     *
     * @param list<CandidateRecord> $records
     */
    public function saveCandidates(array $records, DateTimeInterface $fetchedAt): void
    {
        foreach ($records as $record) {
            $this->execute(
                'INSERT INTO ' . $this->table('tmdb_candidates') . ' (kind, tmdb_id, name, release_date, poster_path, overview, genre_ids, rating, votes, original_language, fetched_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (kind, tmdb_id) DO UPDATE SET name = excluded.name, release_date = excluded.release_date, poster_path = excluded.poster_path,
                     overview = excluded.overview, genre_ids = excluded.genre_ids, rating = excluded.rating, votes = excluded.votes,
                     original_language = excluded.original_language, fetched_at = excluded.fetched_at',
                [
                    $record->kind->value, $record->tmdbId, $record->name, $record->releaseDate, $record->posterPath, $record->overview,
                    json_encode($record->genreIds, JSON_THROW_ON_ERROR), $record->rating, $record->votes, $record->originalLanguage, $this->time($fetchedAt),
                ],
            );
        }
    }

    /** @return array<string, mixed>|null the stored record of a title the server may not have */
    public function candidate(string $kind, int $tmdbId): ?array
    {
        return $this->rows('SELECT * FROM ' . $this->table('tmdb_candidates') . ' WHERE kind = ? AND tmdb_id = ?', [$kind, $tmdbId])[0] ?? null;
    }

    /** A title known only by its name (a missing part of a collection), until its record is fetched. */
    public function insertCandidateName(string $kind, int $tmdbId, string $name, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('tmdb_candidates') . ' (kind, tmdb_id, name, fetched_at) VALUES (?, ?, ?, ?) ON CONFLICT (kind, tmdb_id) DO NOTHING',
            [$kind, $tmdbId, $name, $this->time($at)],
        );
    }

    /**
     * Whether the own record of a known title is missing or older than the refresh age, and was
     * not tried in the last six hours.
     */
    public function candidateToFetch(string $kind, int $tmdbId, int $refreshAfterDays): bool
    {
        return $this->rows(
            'SELECT 1 AS due FROM ' . $this->table('tmdb_candidates') . '
             WHERE kind = ? AND tmdb_id = ? AND (full_fetched_at IS NULL OR full_fetched_at < days_ago(?))
               AND (attempted_at IS NULL OR attempted_at < hours_ago(6))',
            [$kind, $tmdbId, $refreshAfterDays],
        ) !== [];
    }

    /** Notes that the own record of a title was asked for, whatever the answer. */
    public function candidateAttempted(string $kind, int $tmdbId): void
    {
        $this->execute('UPDATE ' . $this->table('tmdb_candidates') . ' SET attempted_at = now() WHERE kind = ? AND tmdb_id = ?', [$kind, $tmdbId]);
    }

    /**
     * The own record of a title the server does not have, with its IMDb id, its content rating and
     * the titles TMDB recommends beside it, which replace those of the record before.
     *
     * @param list<int>   $recommendations TMDB ids, the closest first
     * @param string|null $contentRating   null when TMDB has none for the countries asked for
     */
    public function saveFullCandidate(
        CandidateRecord $record,
        ?string $imdbId,
        array $recommendations,
        DateTimeInterface $fetchedAt,
        ?string $contentRating = null,
        ?string $ratingCountry = null,
    ): void {
        $kind = $record->kind->value;
        $this->saveCandidates([$record], $fetchedAt);
        $this->execute(
            'UPDATE ' . $this->table('tmdb_candidates') . ' SET imdb_id = ?, content_rating = ?, rating_country = ?, full_fetched_at = ?, attempted_at = now() WHERE kind = ? AND tmdb_id = ?',
            [$imdbId, $contentRating, $ratingCountry, $this->time($fetchedAt), $kind, $record->tmdbId],
        );
        $this->execute('DELETE FROM ' . $this->table('candidate_recommendations') . ' WHERE kind = ? AND source_tmdb_id = ?', [$kind, $record->tmdbId]);

        foreach (array_values(array_unique($recommendations)) as $position => $tmdbId) {
            $this->execute(
                'INSERT INTO ' . $this->table('candidate_recommendations') . ' (kind, source_tmdb_id, tmdb_id, position) VALUES (?, ?, ?, ?)',
                [$kind, $record->tmdbId, $tmdbId, $position],
            );
        }
    }

    /**
     * Deletes candidate records, with their recommendations, kept longer than TMDB allows (MET-04).
     * One a list named again since keeps what the list said, without what its own record said.
     */
    public function removeCandidatesFetchedBefore(int $days): void
    {
        $candidates = $this->table('tmdb_candidates');
        $this->execute('DELETE FROM ' . $this->table('candidate_recommendations') . " WHERE (kind, source_tmdb_id) IN (SELECT kind, tmdb_id FROM {$candidates} WHERE fetched_at < days_ago(?) OR full_fetched_at < days_ago(?))", [$days, $days]);
        $this->execute("DELETE FROM {$candidates} WHERE fetched_at < days_ago(?)", [$days]);
        $this->execute("UPDATE {$candidates} SET imdb_id = NULL, content_rating = NULL, rating_country = NULL, full_fetched_at = NULL WHERE full_fetched_at < days_ago(?)", [$days]);
    }

    /**
     * @param list<array{string, int}> $keys kind and TMDB id
     *
     * @return list<array<string, mixed>> kind, tmdb_id, content_rating and rating_country of those whose
     *                                    own record was fetched within the expiry age
     */
    public function candidateRatings(array $keys, int $expireAfterDays): array
    {
        $found = [];

        foreach (array_chunk($keys, 400) as $chunk) {
            $pairs = implode(', ', array_fill(0, count($chunk), '(?, ?)'));
            $binds = array_merge(...array_map(static fn (array $key): array => [$key[0], $key[1]], $chunk));
            $found = [...$found, ...$this->rows(
                'SELECT kind, tmdb_id, content_rating, rating_country FROM ' . $this->table('tmdb_candidates') . " WHERE full_fetched_at >= days_ago(?) AND (kind, tmdb_id) IN (VALUES {$pairs})",
                [$expireAfterDays, ...$binds],
            )];
        }

        return $found;
    }

    /**
     * @param list<array{string, int}> $keys kind and TMDB id
     *
     * @return list<array<string, mixed>> the stored rows of those fetched within the expiry age
     */
    public function candidateRows(array $keys, int $expireAfterDays): array
    {
        $found = [];

        foreach (array_chunk($keys, 400) as $chunk) {
            $pairs = implode(', ', array_fill(0, count($chunk), '(?, ?)'));
            $binds = array_merge(...array_map(static fn (array $key): array => [$key[0], $key[1]], $chunk));
            $found = [...$found, ...$this->rows(
                'SELECT * FROM ' . $this->table('tmdb_candidates') . " WHERE fetched_at >= days_ago(?) AND (kind, tmdb_id) IN (VALUES {$pairs})",
                [$expireAfterDays, ...$binds],
            )];
        }

        return $found;
    }

    /**
     * @param list<int> $personTmdbIds
     *
     * @return list<array{tmdb_id: int|string, filmography: string|null, fresh: int|string}> `fresh` is 1 for a
     *         filmography of the current shape fetched within the refresh age
     */
    public function filmographyRows(array $personTmdbIds, int $refreshAfterDays): array
    {
        return $personTmdbIds === [] ? [] : $this->rows(
            'SELECT tmdb_id, filmography,
                    CASE WHEN filmography IS NOT NULL AND filmography_version >= ' . self::FILMOGRAPHY_VERSION . ' AND details_fetched_at >= days_ago(?) THEN 1 ELSE 0 END AS fresh
             FROM ' . $this->table('people') . ' WHERE tmdb_id IN ?',
            [$refreshAfterDays, $personTmdbIds],
        );
    }

    /**
     * Who a stored filmography credits in these titles.
     *
     * @param list<array{string, int}> $keys kind and TMDB id
     *
     * @return list<array{person: int|string, entry: string}> the person's TMDB id and the entry as JSON
     */
    public function filmographyEntriesFor(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $found = [];

        foreach (array_chunk($keys, 200) as $chunk) {
            $pairs = implode(', ', array_fill(0, count($chunk), '(?, ?)'));
            $found = [...$found, ...$this->rows(
                'SELECT p.tmdb_id AS person, j.value AS entry FROM ' . $this->table('people') . " AS p, json_each(p.filmography) AS j
                 WHERE p.filmography IS NOT NULL AND (json_extract(j.value, '$.kind'), json_extract(j.value, '$.id')) IN (VALUES {$pairs})",
                array_merge(...array_map(static fn (array $key): array => [$key[0], $key[1]], $chunk)),
            )];
        }

        return $found;
    }

    /** @return list<int> TMDB ids, the closest first */
    public function candidateRecommendations(string $kind, int $tmdbId): array
    {
        return array_map(static fn (array $row): int => (int) $row['tmdb_id'], $this->rows(
            'SELECT tmdb_id FROM ' . $this->table('candidate_recommendations') . ' WHERE kind = ? AND source_tmdb_id = ? ORDER BY position',
            [$kind, $tmdbId],
        ));
    }

    public function candidateIsFresh(string $kind, int $tmdbId, int $refreshAfterDays): bool
    {
        return $this->rows(
            'SELECT 1 AS fresh FROM ' . $this->table('tmdb_candidates') . ' WHERE kind = ? AND tmdb_id = ? AND full_fetched_at >= days_ago(?)',
            [$kind, $tmdbId, $refreshAfterDays],
        ) !== [];
    }

    /**
     * @param list<int> $tmdbGenreIds
     *
     * @return array<int, string> names of the genres the server knows, by TMDB id
     */
    public function genreNames(array $tmdbGenreIds): array
    {
        if ($tmdbGenreIds === []) {
            return [];
        }

        $names = [];

        foreach ($this->rows('SELECT tmdb_id, name FROM ' . $this->table('genres') . ' WHERE tmdb_id IN (' . implode(', ', array_fill(0, count($tmdbGenreIds), '?')) . ')', $tmdbGenreIds) as $row) {
            $names[(int) $row['tmdb_id']] = (string) $row['name'];
        }

        return $names;
    }

    /** The day (`YYYY-MM-DD`) up to which the change list of a kind was read, or null. */
    public function changesCheckedOn(string $kind): ?string
    {
        $row = $this->rows('SELECT checked_on FROM ' . $this->table('tmdb_change_checks') . ' WHERE kind = ?', [$kind])[0] ?? null;

        return $row === null ? null : (string) $row['checked_on'];
    }

    public function changesChecked(string $kind, string $day): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('tmdb_change_checks') . ' (kind, checked_on) VALUES (?, ?)
             ON CONFLICT (kind) DO UPDATE SET checked_on = excluded.checked_on',
            [$kind, $day],
        );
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

        foreach (['title_matches', 'title_genres', 'credits', 'title_extras', 'title_recommendations', 'title_translations'] as $table) {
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
        $old    = 'fetched_at < days_ago(?)';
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
