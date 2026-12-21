<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Tmdb;

use DateTimeImmutable;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\CollectionDetails;
use Modules\Metadata\Data\CollectionPart;
use Modules\Metadata\Data\CollectionSummary;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CreditRole;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\FilmographyEntry;
use Modules\Metadata\Data\Genre;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\PersonDetails;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\SeasonDetails;
use Modules\Metadata\Data\SeasonSummary;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Data\TitleExtras;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;

/**
 * Turns decoded TMDB responses into data objects. Identifiers and the names of
 * titles, people and genres are required; anything else that is missing or
 * malformed becomes null. Text is passed through unescaped: views must escape it.
 */
class TmdbMapper
{
    /** A filmography keeps this many credits, the newest. */
    private const FILMOGRAPHY = 400;

    /** TMDB's genres "News" and "Talk": a guest on such a show did not act in it. */
    private const GUEST_GENRES = [10763, 10767];

    /** A "character" that is the person themselves, or old footage of them: an appearance, not a role. */
    private const AS_THEMSELVES = '/^(?:self|himself|herself|themselves)\b|\barchive\b/iu';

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
     * @param list<string>            $countries whose content rating is taken, the first that has one
     * @param string                  $language  the language the answer was asked in ("en")
     * @param list<string>            $translate the other languages whose texts are kept
     */
    public function movie(array $data, array $countries, DateTimeImmutable $fetchedAt, string $language = 'en', array $translate = []): MovieDetails
    {
        $releaseDate = $this->date($data, 'release_date');
        $credits     = $this->object($data, 'credits');
        [$certification, $country] = $this->firstRating($countries, fn (string $c): ?string => $this->movieContentRating($this->object($data, 'release_dates'), $c));

        return new MovieDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'title'),
            $this->string($data, 'original_title'),
            $releaseDate,
            $this->year($releaseDate),
            $this->runtimeMs($data),
            $this->string($data, 'overview'),
            $this->rating($data),
            $certification,
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $this->genres($data),
            $this->credits($this->rows($credits, 'cast'), $this->rows($credits, 'crew')),
            $fetchedAt,
            $this->collectionOf($data),
            $this->extras($data, $language, $translate, TitleKind::Movie),
            $country,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function collection(array $data, DateTimeImmutable $fetchedAt): CollectionDetails
    {
        $parts = [];

        foreach ($this->rows($data, 'parts') as $row) {
            $id   = $this->int($row, 'id');
            $name = $this->string($row, 'title');

            if ($id !== null && $name !== null) {
                $parts[] = new CollectionPart($id, $name, $this->date($row, 'release_date'));
            }
        }

        return new CollectionDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'name'),
            $this->string($data, 'overview'),
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $fetchedAt,
            $parts,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $countries whose content rating is taken, the first that has one
     * @param string                  $language  the language the answer was asked in ("en")
     * @param list<string>            $translate the other languages whose texts are kept
     */
    public function show(array $data, array $countries, DateTimeImmutable $fetchedAt, string $language = 'en', array $translate = []): ShowDetails
    {
        $firstAirDate = $this->date($data, 'first_air_date');
        $credits      = $this->object($data, 'aggregate_credits');
        [$rating, $country] = $this->firstRating($countries, fn (string $c): ?string => $this->showContentRating($this->object($data, 'content_ratings'), $c));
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
            $rating,
            $this->imagePath($data, 'poster_path'),
            $this->imagePath($data, 'backdrop_path'),
            $this->genres($data),
            $this->credits($this->rows($credits, 'cast'), $this->rows($credits, 'crew')),
            $seasons,
            $fetchedAt,
            $this->extras($data, $language, $translate, TitleKind::Show),
            $country,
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
     * @param array<array-key, mixed> $data
     * @param list<string>            $translate the languages whose biography is kept beside the answer's own
     */
    public function person(array $data, DateTimeImmutable $fetchedAt, string $language = 'en', array $translate = []): PersonDetails
    {
        $biographies = [];
        $own         = $this->string($data, 'biography');

        if ($own !== null) {
            $biographies[$language] = $own;
        }

        foreach ($this->translated($data, $translate) as $locale => $texts) {
            $text = $this->string($texts, 'biography');

            if ($text !== null) {
                $biographies[$locale] = $text;
            }
        }

        return new PersonDetails(
            $this->requiredInt($data, 'id'),
            $this->requiredString($data, 'name'),
            $biographies,
            $this->date($data, 'birthday'),
            $this->date($data, 'deathday'),
            $this->string($data, 'place_of_birth'),
            $this->imagePath($data, 'profile_path'),
            $fetchedAt,
            $this->imdbPerson($data),
            $this->filmography($this->object($data, 'combined_credits')),
        );
    }

    /**
     * Every movie and show a person is credited in, from `combined_credits`: once per title and
     * role, the newest first and those without a date last. Left out: adult titles, and for an
     * actor what they did not act in: news and talk shows they were a guest of, appearances as
     * themselves and archive footage.
     *
     * @param array<array-key, mixed> $credits with `cast` and `crew`
     *
     * @return list<FilmographyEntry>
     */
    private function filmography(array $credits): array
    {
        $found = [];

        foreach ($this->rows($credits, 'cast') as $row) {
            if (
                array_intersect(self::GUEST_GENRES, $this->object($row, 'genre_ids')) !== []
                || preg_match(self::AS_THEMSELVES, (string) $this->string($row, 'character')) === 1
            ) {
                continue;
            }

            $entry = $this->filmographyEntry($row, CreditRole::Actor);

            if ($entry === null) {
                continue;
            }

            $key      = "actor:{$entry[1]->kind->value}:{$entry[1]->tmdbId}";
            $previous = $found[$key][1] ?? null;

            // A show lists a person once for each role played in it.
            $found[$key] = $previous === null ? $entry : [$entry[0], new FilmographyEntry(
                $previous->kind,
                $previous->tmdbId,
                $previous->name,
                $previous->year,
                CreditRole::Actor,
                implode(' / ', array_unique(array_filter([$previous->character, $entry[1]->character]))) ?: null,
                $previous->posterPath,
                $previous->episodes === null && $entry[1]->episodes === null ? null : (int) $previous->episodes + (int) $entry[1]->episodes,
                $previous->order,
                $previous->record,
            )];
        }

        foreach ($this->rows($credits, 'crew') as $row) {
            $roles = array_filter([
                $this->string($row, 'job') === 'Director' ? CreditRole::Director : null,
                $this->string($row, 'department') === 'Writing' ? CreditRole::Writer : null,
            ]);

            foreach ($roles as $role) {
                $entry = $this->filmographyEntry($row, $role);

                if ($entry !== null) {
                    $found["{$role->value}:{$entry[1]->kind->value}:{$entry[1]->tmdbId}"] ??= $entry;
                }
            }
        }

        // Dates as text sort like dates; no date sorts last.
        usort($found, static fn (array $a, array $b): int => [$b[0], $a[1]->name] <=> [$a[0], $b[1]->name]);

        return array_map(static fn (array $entry): FilmographyEntry => $entry[1], array_slice($found, 0, self::FILMOGRAPHY));
    }

    /**
     * @param array<array-key, mixed> $row one credit of `combined_credits`
     *
     * @return array{string, FilmographyEntry}|null the date ("" when unknown) and the entry; null for what is not kept
     */
    private function filmographyEntry(array $row, CreditRole $role): ?array
    {
        $kind = match ($this->string($row, 'media_type')) {
            'movie' => TitleKind::Movie,
            'tv'    => TitleKind::Show,
            default => null,
        };
        $id   = $this->int($row, 'id');
        $name = $this->string($row, $kind === TitleKind::Movie ? 'title' : 'name');

        if ($kind === null || $id === null || $name === null || ($row['adult'] ?? false) === true) {
            return null;
        }

        $date     = $this->date($row, $kind === TitleKind::Movie ? 'release_date' : 'first_air_date');
        $episodes = $this->int($row, 'episode_count');

        $order = $this->int($row, 'order');

        return [(string) $date, new FilmographyEntry(
            $kind,
            $id,
            $name,
            $this->year($date),
            $role,
            $role === CreditRole::Actor ? $this->string($row, 'character') : null,
            $this->imagePath($row, 'poster_path'),
            $kind === TitleKind::Show && $episodes !== null && $episodes > 0 ? $episodes : null,
            // Billing: movies only; a show's credit has the number of episodes instead.
            $kind === TitleKind::Movie && $role === CreditRole::Actor && $order !== null && $order >= 0 ? $order : null,
            $this->candidate($row, $kind),
        )];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function imdbPerson(array $data): ?string
    {
        $id = $this->string($data, 'imdb_id');

        return $id !== null && preg_match('/^nm\d{5,12}$/D', $id) === 1 ? $id : null;
    }

    /**
     * Every name TMDB knows a movie or show by: its own, the original, the alternative titles
     * and the translated ones.
     *
     * @param array<array-key, mixed> $data the details with `alternative_titles` and `translations`
     *
     * @return list<string>
     */
    public function names(array $data): array
    {
        $names = [];

        foreach (['title', 'name', 'original_title', 'original_name'] as $key) {
            $names[] = $this->string($data, $key);
        }

        $alternative = $this->object($data, 'alternative_titles');

        // A movie lists them as "titles", a show as "results".
        foreach ([...$this->rows($alternative, 'titles'), ...$this->rows($alternative, 'results')] as $row) {
            $names[] = $this->string($row, 'title');
        }

        foreach ($this->rows($this->object($data, 'translations'), 'translations') as $row) {
            $texts   = $this->object($row, 'data');
            $names[] = $this->string($texts, 'title') ?? $this->string($texts, 'name');
        }

        return array_values(array_unique(array_filter($names, static fn (?string $name): bool => $name !== null)));
    }

    /**
     * @param array<array-key, mixed> $data one page of "movie/changes" or "tv/changes"
     *
     * @return array{ids: list<int>, pages: int}
     */
    public function changes(array $data): array
    {
        if (! is_array($data['results'] ?? null)) {
            throw new InvalidResponseException('TMDB change list has no results.');
        }

        $ids = [];

        foreach ($this->rows($data, 'results') as $row) {
            $id = $this->int($row, 'id');

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return ['ids' => $ids, 'pages' => max(1, $this->int($data, 'total_pages') ?? 1)];
    }

    /**
     * @param array<array-key, mixed> $data     the details of a movie or show
     * @param list<string>            $translate
     * @param TitleKind               $kind     of the title, and so of what TMDB recommends beside it
     */
    private function extras(array $data, string $language, array $translate, TitleKind $kind): TitleExtras
    {
        $status       = $this->string($data, 'status');
        $countries    = $data['origin_country'] ?? null;
        $country      = is_array($countries) && is_string($countries[0] ?? null) ? $countries[0] : null;
        $imdb         = $this->string($data, 'imdb_id') ?? $this->string($this->object($data, 'external_ids'), 'imdb_id');
        $original     = $this->string($data, 'original_language');
        $recommended  = [];
        $candidates   = [];
        $translations = [];

        foreach ($this->rows($this->object($data, 'recommendations'), 'results') as $row) {
            $id = $this->int($row, 'id');

            if ($id !== null) {
                $recommended[] = $id;
            }

            $record = $this->candidate($row, $kind);

            if ($record !== null && ! isset($candidates[$record->tmdbId])) {
                $candidates[$record->tmdbId] = $record;
            }
        }

        foreach ($this->translated($data, $translate) as $locale => $texts) {
            $translation = [
                'name'     => $this->string($texts, 'title') ?? $this->string($texts, 'name'),
                'overview' => $this->string($texts, 'overview'),
                'tagline'  => $this->string($texts, 'tagline'),
            ];

            if (array_filter($translation) !== []) {
                $translations[$locale] = $translation;
            }
        }

        return new TitleExtras(
            $this->string($data, 'tagline'),
            $status === null ? null : (preg_replace('/[^a-z]+/', '_', strtolower($status)) ?: null),
            $original !== null && preg_match('/^[a-z]{2,3}$/D', $original) === 1 ? $original : null,
            $country !== null && preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null,
            $imdb !== null && preg_match('/^tt\d{5,12}$/D', $imdb) === 1 ? $imdb : null,
            $this->string($this->rows($data, 'networks')[0] ?? [], 'name'),
            $this->date($this->object($data, 'next_episode_to_air'), 'air_date'),
            $this->trailer($this->rows($this->object($data, 'videos'), 'results'), $language),
            $this->logo($this->rows($this->object($data, 'images'), 'logos'), $language),
            array_values(array_unique($recommended)),
            $translations,
            array_values($candidates),
            $this->int($data, 'vote_count'),
        );
    }

    /**
     * A row of a list TMDB sends (recommendations, a person's credits) as the record of a title.
     *
     * @param array<array-key, mixed> $row
     *
     * @return CandidateRecord|null null for an adult title, and for a row without an id or a name
     */
    public function candidate(array $row, TitleKind $kind): ?CandidateRecord
    {
        $id       = $this->int($row, 'id');
        $name     = $this->string($row, $kind === TitleKind::Movie ? 'title' : 'name');
        $language = $this->string($row, 'original_language');

        if ($id === null || $id < 1 || $name === null || ($row['adult'] ?? false) === true || ($row['softcore'] ?? false) === true) {
            return null;
        }

        $genres = array_values(array_unique(array_filter(
            $this->object($row, 'genre_ids'),
            static fn (mixed $genre): bool => is_int($genre) && $genre > 0,
        )));

        return new CandidateRecord(
            $kind,
            $id,
            $name,
            $this->date($row, $kind === TitleKind::Movie ? 'release_date' : 'first_air_date'),
            $this->imagePath($row, 'poster_path'),
            $this->string($row, 'overview'),
            $genres,
            $this->rating($row),
            $this->int($row, 'vote_count'),
            $language !== null && preg_match('/^[a-z]{2,3}$/D', $language) === 1 ? $language : null,
        );
    }

    /**
     * The texts of the wanted languages among the `translations` of an answer. A language with
     * several regions gives the first that has anything.
     *
     * @param array<array-key, mixed> $data
     * @param list<string>            $locales
     *
     * @return array<string, array<array-key, mixed>> by language
     */
    private function translated(array $data, array $locales): array
    {
        $found = [];

        foreach ($this->rows($this->object($data, 'translations'), 'translations') as $row) {
            $locale = $this->string($row, 'iso_639_1');
            $texts  = array_filter($this->object($row, 'data'), static fn (mixed $text): bool => is_string($text) && trim($text) !== '');

            if ($locale !== null && in_array($locale, $locales, true) && $texts !== [] && ! isset($found[$locale])) {
                $found[$locale] = $texts;
            }
        }

        return $found;
    }

    /**
     * The YouTube trailer: an official one first, then one in the language asked for.
     *
     * @param list<array<array-key, mixed>> $videos
     */
    private function trailer(array $videos, string $language): ?string
    {
        $best = null;
        $rank = -1;

        foreach ($videos as $video) {
            $key = $this->string($video, 'key');

            if (
                $this->string($video, 'site') !== 'YouTube' || $this->string($video, 'type') !== 'Trailer'
                || $key === null || preg_match('/^[A-Za-z0-9_-]{6,20}$/D', $key) !== 1
            ) {
                continue;
            }

            $score = (($video['official'] ?? false) === true ? 2 : 0) + ($this->string($video, 'iso_639_1') === $language ? 1 : 0);

            if ($score > $rank) {
                [$best, $rank] = [$key, $score];
            }
        }

        return $best;
    }

    /**
     * The title drawn as a picture: in the language asked for, else English, else without
     * words; among those the best liked. SVG files are left out (they are not resized).
     *
     * @param list<array<array-key, mixed>> $logos
     */
    private function logo(array $logos, string $language): ?string
    {
        $best = null;
        $rank = -1.0;

        foreach ($logos as $logo) {
            $path = $this->imagePath($logo, 'file_path');

            if ($path === null || str_ends_with($path, '.svg')) {
                continue;
            }

            $spoken = $this->string($logo, 'iso_639_1');
            $score  = match (true) {
                $spoken === $language => 300,
                $spoken === 'en'      => 200,
                $spoken === null      => 100,
                default               => 0,
            } + (float) ($this->number($logo, 'vote_average') ?? 0);

            if ($score > $rank) {
                [$best, $rank] = [$path, $score];
            }
        }

        return $best;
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
     * The content rating of the first country that has one (PRO-05).
     *
     * @param list<string>                   $countries
     * @param callable(string): (string|null) $of        the rating of one country
     *
     * @return array{string|null, string|null} the rating and its country
     */
    private function firstRating(array $countries, callable $of): array
    {
        foreach ($countries as $country) {
            $rating = $of($country);

            if ($rating !== null) {
                return [$rating, $country];
            }
        }

        return [null, null];
    }

    /**
     * Certification of the region, preferring the theatrical release (type 3), otherwise any
     * release that has one. TMDB sends an empty certification for releases without one.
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
