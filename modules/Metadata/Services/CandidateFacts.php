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

    /** @return array<int, int> how many candidate records have each genre, by TMDB genre id */
    public function recordsWithGenre(): array
    {
        $counts = [];

        foreach ($this->metadata->candidateGenreLists($this->expireAfterDays) as $list) {
            $genres = json_decode($list, true);

            foreach (is_array($genres) ? array_unique(array_filter($genres, is_int(...))) : [] as $genre) {
                $counts[$genre] = ($counts[$genre] ?? 0) + 1;
            }
        }

        return $counts;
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
