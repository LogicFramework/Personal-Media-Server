<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Tmdb;

use DateTimeImmutable;
use Modules\Metadata\Data\CollectionDetails;
use Modules\Metadata\Data\CollectionSummary;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CreditRole;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\Genre;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\SeasonDetails;
use Modules\Metadata\Data\SeasonSummary;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;

/**
 * Turns decoded TMDB responses into data objects. Identifiers and the names of
 * titles, people and genres are required; anything else that is missing or
 * malformed becomes null. Text is passed through unescaped: views must escape it.
 */
class TmdbMapper
{
    public static function isImagePath(string $path): bool
    {
        return preg_match('#^/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|svg)$#D', $path) === 1;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<SearchResult>
     */
    public function searchResults(array $data, TitleKind $kind, DateTimeImmutable $fetchedAt): array
    {
        if (! is_array($data['results'] ?? null)) {
            throw new InvalidResponseException('TMDB search response has no result list.');
        }

        [$name, $originalName, $date] = $kind === TitleKind::Movie
            ? ['title', 'original_title', 'release_date']
            : ['name', 'original_name', 'first_air_date'];

        $results = [];

        foreach ($this->rows($data, 'results') as $row) {
            $releaseDate = $this->date($row, $date);

            $results[] = new SearchResult(
                $kind,
                $this->requiredInt($row, 'id'),
                $this->requiredString($row, $name),
                $this->string($row, $originalName),
                $releaseDate,
                $this->year($releaseDate),
                $this->string($row, 'overview'),
                (float) ($this->number($row, 'popularity') ?? 0),
                $this->imagePath($row, 'poster_path'),
                $fetchedAt,
            );
        }

        return $results;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function movie(array $data, string $region, DateTimeImmutable $fetchedAt): MovieDetails
    {
        $releaseDate = $this->date($data, 'release_date');
        $credits     = $this->object($data, 'credits');

        return new MovieDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'title'),
            $this->string($data, 'original_title'),
            $releaseDate,
            $this->year($releaseDate),
            $this->runtimeMs($data),
            $this->string($data, 'overview'),
            $this->rating($data),
            $this->movieContentRating($this->object($data, 'release_dates'), $region),
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $this->genres($data),
            $this->credits($this->rows($credits, 'cast'), $this->rows($credits, 'crew')),
            $fetchedAt,
            $this->collectionOf($data),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function collection(array $data, DateTimeImmutable $fetchedAt): CollectionDetails
    {
        return new CollectionDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'name'),
            $this->string($data, 'overview'),
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $fetchedAt,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function show(array $data, string $region, DateTimeImmutable $fetchedAt): ShowDetails
    {
        $firstAirDate = $this->date($data, 'first_air_date');
        $credits      = $this->object($data, 'aggregate_credits');
        $seasons      = [];

        foreach ($this->rows($data, 'seasons') as $row) {
            $seasons[] = new SeasonSummary(
                $this->requiredInt($row, 'id'),
                $this->requiredInt($row, 'season_number'),
                $this->string($row, 'name') ?? '',
                $this->date($row, 'air_date'),
                $this->string($row, 'overview'),
                $this->imagePath($row, 'poster_path'),
                $this->int($row, 'episode_count') ?? 0,
            );
        }

        return new ShowDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'name'),
            $this->string($data, 'original_name'),
            $firstAirDate,
            $this->year($firstAirDate),
            $this->string($data, 'overview'),
            $this->rating($data),
            $this->showContentRating($this->object($data, 'content_ratings'), $region),
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $this->genres($data),
            $this->credits($this->rows($credits, 'cast'), $this->rows($credits, 'crew')),
            $seasons,
            $fetchedAt,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function season(array $data, int $showId, DateTimeImmutable $fetchedAt): SeasonDetails
    {
        $episodes = [];

        foreach ($this->rows($data, 'episodes') as $row) {
            $episodes[] = $this->episode($row, $showId, $fetchedAt);
        }

        return new SeasonDetails(
            $this->requiredInt($data, 'id'),
            $showId,
            $this->requiredInt($data, 'season_number'),
            $this->string($data, 'name') ?? '',
            $this->date($data, 'air_date'),
            $this->string($data, 'overview'),
            $this->imagePath($data, 'poster_path'),
            $episodes,
            $fetchedAt,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function episode(array $data, int $showId, DateTimeImmutable $fetchedAt): EpisodeDetails
    {
        return new EpisodeDetails(
            $this->requiredInt($data, 'id'),
            $showId,
            $this->requiredInt($data, 'season_number'),
            $this->requiredInt($data, 'episode_number'),
            $this->string($data, 'name') ?? '',
            $this->date($data, 'air_date'),
            $this->runtimeMs($data),
            $this->string($data, 'overview'),
            $this->rating($data),
            $this->imagePath($data, 'still_path'),
            $this->credits($this->rows($data, 'guest_stars'), $this->rows($data, 'crew')),
            $fetchedAt,
        );
    }

    /**
     * @param list<array<array-key, mixed>> $cast
     * @param list<array<array-key, mixed>> $crew
     *
     * @return list<Credit>
     */
    private function credits(array $cast, array $crew): array
    {
        return [...$this->actors($cast), ...$this->directorsAndWriters($crew)];
    }

    /**
     * Movie and episode cast carry `character`; aggregate show cast carries `roles`.
     *
     * @param list<array<array-key, mixed>> $rows
     *
     * @return list<Credit>
     */
    private function actors(array $rows): array
    {
        $credits = [];

        foreach ($rows as $index => $row) {
            $characters = [];

            foreach ([$row, ...$this->rows($row, 'roles')] as $role) {
                $character = $this->string($role, 'character');

                if ($character !== null) {
                    $characters[] = $character;
                }
            }

            $credits[] = new Credit(
                $this->requiredInt($row, 'id'),
                $this->requiredString($row, 'name'),
                CreditRole::Actor,
                $characters === [] ? null : implode(' / ', array_unique($characters)),
                $this->int($row, 'order') ?? $index,
                $this->imagePath($row, 'profile_path'),
            );
        }

        return $credits;
    }

    /**
     * Once per person and role. Movie and episode crew carry `job`; aggregate
     * show crew carries `jobs`.
     *
     * @param list<array<array-key, mixed>> $rows
     *
     * @return list<Credit>
     */
    private function directorsAndWriters(array $rows): array
    {
        $credits = [];

        foreach ($rows as $row) {
            $roles = [];

            if ($this->string($row, 'department') === 'Writing') {
                $roles[] = CreditRole::Writer;
            }

            foreach ([$row, ...$this->rows($row, 'jobs')] as $job) {
                if ($this->string($job, 'job') === 'Director') {
                    $roles[] = CreditRole::Director;
                }
            }

            foreach ($roles as $role) {
                $id = $this->requiredInt($row, 'id');

                $credits["{$role->value}:{$id}"] ??= new Credit(
                    $id,
                    $this->requiredString($row, 'name'),
                    $role,
                    null,
                    count($credits),
                    $this->imagePath($row, 'profile_path'),
                );
            }
        }

        return array_values($credits);
    }

    /**
     * Certification of the region, preferring the theatrical release (type 3).
     *
     * @param array<array-key, mixed> $data
     */
    private function movieContentRating(array $data, string $region): ?string
    {
        $fallback = null;

        foreach ($this->rows($data, 'results') as $country) {
            if ($this->string($country, 'iso_3166_1') !== $region) {
                continue;
            }

            foreach ($this->rows($country, 'release_dates') as $release) {
                $certification = $this->string($release, 'certification');

                if ($certification !== null && $this->int($release, 'type') === 3) {
                    return $certification;
                }

                $fallback ??= $certification;
            }
        }

        return $fallback;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function showContentRating(array $data, string $region): ?string
    {
        foreach ($this->rows($data, 'results') as $row) {
            if ($this->string($row, 'iso_3166_1') === $region) {
                return $this->string($row, 'rating');
            }
        }

        return null;
    }

    /**
     * TMDB sends null for a movie of no collection. A collection without a
     * usable number or name is as good as none.
     *
     * @param array<array-key, mixed> $data
     */
    private function collectionOf(array $data): ?CollectionSummary
    {
        $row = $this->object($data, 'belongs_to_collection');
        $id  = $this->int($row, 'id');
        $name = $this->string($row, 'name');

        return $id === null || $id < 1 || $name === null
            ? null
            : new CollectionSummary($id, $name, $this->imagePath($row, 'poster_path'), $this->imagePath($row, 'backdrop_path'));
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<Genre>
     */
    private function genres(array $data): array
    {
        $genres = [];

        foreach ($this->rows($data, 'genres') as $row) {
            $genres[] = new Genre($this->requiredInt($row, 'id'), $this->requiredString($row, 'name'));
        }

        return $genres;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function object(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     */
    private function rows(array $data, string $key): array
    {
        return array_values(array_filter($this->object($data, $key), is_array(...)));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function int(array $data, string $key): ?int
    {
        return is_int($data[$key] ?? null) ? $data[$key] : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function number(array $data, string $key): int|float|null
    {
        $value = $data[$key] ?? null;

        return is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function requiredInt(array $data, string $key): int
    {
        return $this->int($data, $key)
            ?? throw new InvalidResponseException("TMDB response lacks the number \"{$key}\".");
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function requiredString(array $data, string $key): string
    {
        return $this->string($data, $key)
            ?? throw new InvalidResponseException("TMDB response lacks the text \"{$key}\".");
    }

    /**
     * TMDB sends "" for unknown dates.
     *
     * @param array<array-key, mixed> $data
     */
    private function date(array $data, string $key): ?string
    {
        $value = $this->string($data, $key);

        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    private function year(?string $date): ?int
    {
        return $date === null ? null : (int) substr($date, 0, 4);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function runtimeMs(array $data): ?int
    {
        $minutes = $this->int($data, 'runtime');

        return $minutes !== null && $minutes > 0 ? $minutes * 60_000 : null;
    }

    /**
     * An average without votes means "not rated", not zero.
     *
     * @param array<array-key, mixed> $data
     */
    private function rating(array $data): ?float
    {
        $average = $this->number($data, 'vote_average');

        if ($average === null || $average <= 0 || $average > 10 || $this->int($data, 'vote_count') === 0) {
            return null;
        }

        return round((float) $average, 1);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function imagePath(array $data, string $key): ?string
    {
        $path = $this->string($data, $key);

        return $path !== null && self::isImagePath($path) ? $path : null;
    }
}
