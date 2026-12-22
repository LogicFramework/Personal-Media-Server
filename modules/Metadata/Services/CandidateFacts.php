<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Repositories\MetadataRepository;

/**
 * What is stored about movies and shows the server may not have, for suggestions. Reads only;
 * what is older than TMDB allows is never returned, even before the tidy-up deletes it.
 */
class CandidateFacts
{
    public function __construct(
        private readonly MetadataRepository $metadata,
        private readonly int $refreshAfterDays,
        private readonly int $expireAfterDays,
    ) {
    }

    /**
     * @param list<array{string, int}> $keys kind ("movie", "show") and TMDB id
     *
     * @return array<string, CandidateRecord> keyed "movie:603"; a key without a stored record is absent
     */
    public function records(array $keys): array
    {
        $found = [];

        foreach ($this->metadata->candidateRows($keys, $this->expireAfterDays) as $row) {
            $genres = json_decode((string) $row['genre_ids'], true);
            $record = new CandidateRecord(
                TitleKind::from((string) $row['kind']),
                (int) $row['tmdb_id'],
                (string) $row['name'],
                $row['release_date'] ?? null,
                $row['poster_path'] ?? null,
                $row['overview'] ?? null,
                is_array($genres) ? array_values(array_filter($genres, is_int(...))) : [],
                isset($row['rating']) ? (float) $row['rating'] : null,
                isset($row['votes']) ? (int) $row['votes'] : null,
                $row['original_language'] ?? null,
            );
            $found[$row['kind'] . ':' . $row['tmdb_id']] = $record;
        }

        return $found;
    }

    /**
     * @param list<array{string, int}> $keys
     *
     * @return array<string, string> IMDb ids of those whose own record was fetched, keyed "movie:603"
     */
    public function imdbIds(array $keys): array
    {
        $found = [];

        foreach ($this->metadata->candidateRows($keys, $this->expireAfterDays) as $row) {
            if (($row['imdb_id'] ?? null) !== null) {
                $found[$row['kind'] . ':' . $row['tmdb_id']] = (string) $row['imdb_id'];
            }
        }

        return $found;
    }

    /**
     * The content ratings of titles whose own record was fetched.
     *
     * @param list<array{string, int}> $keys
     *
     * @return array<string, array{label: string|null, country: string|null}> keyed "movie:603"; no label when TMDB
     *         has none. A title TMDB was not asked about, or too long ago, is absent
     */
    public function contentRatings(array $keys): array
    {
        $found = [];

        foreach ($this->metadata->candidateRatings($keys, $this->expireAfterDays) as $row) {
            $found[$row['kind'] . ':' . $row['tmdb_id']] = ['label' => $row['content_rating'] ?? null, 'country' => $row['rating_country'] ?? null];
        }

        return $found;
    }

    /** @return list<int> what TMDB recommends beside a title the server does not have, the closest first */
    public function recommendationsOf(string $kind, int $tmdbId): array
    {
        return $this->metadata->candidateRecommendations($kind, $tmdbId);
    }

    /** Whether the own record of a title was fetched within the refresh age. */
    public function isFresh(string $kind, int $tmdbId): bool
    {
        return $this->metadata->candidateIsFresh($kind, $tmdbId, $this->refreshAfterDays);
    }

    /**
     * The stored filmographies of people, for their other titles.
     *
     * @param list<int> $personTmdbIds
     *
     * @return array<int, array{fresh: bool, entries: list<array{kind: string, id: int, role: string, order: int|null, episodes: int|null}>}>
     *         by TMDB person id; a person without a stored row is absent. `fresh`: of the current shape and
     *         fetched within the refresh age
     */
    public function filmographies(array $personTmdbIds): array
    {
        $found = [];

        foreach ($this->metadata->filmographyRows(array_values(array_unique($personTmdbIds)), $this->refreshAfterDays) as $row) {
            $entries = json_decode((string) ($row['filmography'] ?? ''), true);
            $found[(int) $row['tmdb_id']] = [
                'fresh'   => (int) $row['fresh'] === 1,
                'entries' => is_array($entries) ? array_values(array_filter(array_map(self::entry(...), $entries))) : [],
            ];
        }

        return $found;
    }

    /**
     * Who the stored filmographies credit in these titles.
     *
     * @param list<array{string, int}> $keys kind and TMDB id
     *
     * @return array<string, list<array{tmdbId: int, role: string, order: int|null, episodes: int|null}>> keyed "movie:603"
     */
    public function creditsIn(array $keys): array
    {
        $found = [];

        foreach ($this->metadata->filmographyEntriesFor($keys) as $row) {
            $entry = self::entry(json_decode((string) $row['entry'], true));

            if ($entry !== null) {
                $found[$entry['kind'] . ':' . $entry['id']][] = ['tmdbId' => (int) $row['person'], 'role' => $entry['role'], 'order' => $entry['order'], 'episodes' => $entry['episodes']];
            }
        }

        return $found;
    }

    /** @return array{kind: string, id: int, role: string, order: int|null, episodes: int|null}|null */
    private static function entry(mixed $entry): ?array
    {
        if (! is_array($entry) || ! in_array($entry['kind'] ?? null, ['movie', 'show'], true) || ! is_int($entry['id'] ?? null) || ! is_string($entry['role'] ?? null)) {
            return null;
        }

        return [
            'kind'     => $entry['kind'],
            'id'       => $entry['id'],
            'role'     => $entry['role'],
            'order'    => is_int($entry['order'] ?? null) ? $entry['order'] : null,
            'episodes' => is_int($entry['episodes'] ?? null) ? $entry['episodes'] : null,
        ];
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return array<int, string> names of the people the server knows, by TMDB id
     */
    public function personNames(array $tmdbIds): array
    {
        return $this->metadata->personNames(array_values(array_unique($tmdbIds)));
    }

    /**
     * @param list<int> $tmdbGenreIds
     *
     * @return array<int, string> names of the genres the server knows, by TMDB id
     */
    public function genreNames(array $tmdbGenreIds): array
    {
        return $this->metadata->genreNames(array_values(array_unique($tmdbGenreIds)));
    }
}
