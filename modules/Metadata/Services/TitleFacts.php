<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\TitleKind;
use Modules\Catalog\Services\TitleSubquery;
use Modules\Metadata\Repositories\FactsRepository;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Services\Tmdb\TmdbMapper;

/**
 * Genres and people for the pages and the search. Only titles whose metadata is
 * current have any, so a renamed title never shows old facts. It trusts its
 * caller: which titles may be seen is decided by the catalog.
 */
class TitleFacts
{
    private const MAX_SEARCH = 100;

    /**
     * @param string $language the language the titles are described in ("en"); the others are translations
     */
    public function __construct(
        private readonly CatalogMetadata $catalog,
        private readonly FactsRepository $facts,
        private readonly ?ImageRepository $images = null,
        private readonly string $language = 'en',
    ) {
    }

    /**
     * What else TMDB says about a movie or show, and its texts in the reader's language where
     * TMDB has them.
     *
     * @return array{
     *     tagline: string|null, status: string|null, originalLanguage: string|null, originCountry: string|null,
     *     imdbId: string|null, network: string|null, nextAirDate: string|null, trailerKey: string|null,
     *     name: string|null, overview: string|null
     * } `name` and `overview` are null unless translated
     */
    public function extrasOf(int $titleId, string $locale): array
    {
        $row   = $this->catalog->matched([$titleId]) === [] ? null : $this->facts->extrasOf($titleId);
        $texts = $row === null ? [] : ($this->translations([$titleId], $locale)[$titleId] ?? []);

        return [
            'tagline'          => $texts['tagline'] ?? $row['tagline'] ?? null,
            'status'           => $row['status'] ?? null,
            'originalLanguage' => $row['original_language'] ?? null,
            'originCountry'    => $row['origin_country'] ?? null,
            'imdbId'           => $row['imdb_id'] ?? null,
            'network'          => $row['network'] ?? null,
            'nextAirDate'      => $row['next_air_date'] ?? null,
            'trailerKey'       => $row['trailer_key'] ?? null,
            'name'             => $texts['name'] ?? null,
            'overview'         => $texts['overview'] ?? null,
        ];
    }

    /**
     * The IMDb number TMDB gave each movie and show, for matching another server's watch history
     * (ADM-10). It trusts its caller.
     *
     * @return array<int, string> by title id
     */
    public function imdbIds(): array
    {
        return $this->facts->imdbIds();
    }

    /**
     * The names and summaries of titles in the reader's language, for those TMDB has them of.
     * Nothing for the language the titles are described in already.
     *
     * @param list<int> $titleIds titles the caller knows to be current
     *
     * @return array<int, array{name: string|null, overview: string|null, tagline: string|null}> by title id
     */
    public function translations(array $titleIds, string $locale): array
    {
        $locale = strtolower(substr($locale, 0, 2));

        return $locale === $this->language ? [] : $this->facts->translationsOf($titleIds, $locale);
    }

    /**
     * The movies or shows on this server that TMDB recommends beside one, the closest first.
     * Whether the reader may see them is the caller's filter.
     *
     * @return list<int> title ids
     */
    public function recommendedFor(int $titleId, TitleKind $kind): array
    {
        if ($this->catalog->matched([$titleId]) === []) {
            return [];
        }

        $records = $this->facts->recommendedOf($titleId);
        $here    = $this->catalog->ofRecords($kind, $records);

        return array_values(array_filter(array_map(static fn (int $record): ?int => $here[$record] ?? null, $records)));
    }

    /**
     * What suggestions read of titles a profile watched or marked: TMDB's genre ids, who made
     * them and what TMDB recommends beside them. Only titles with current metadata; whether the
     * reader may see them is the caller's filter.
     *
     * @param list<int> $titleIds
     *
     * @return array<int, array{genres: list<int>, credits: list<array{tmdbId: int, role: string, order: int|null}>, recommends: list<int>}> by title id
     */
    public function tasteFactsOf(array $titleIds): array
    {
        $current = $this->catalog->matched($titleIds);
        $found   = array_fill_keys($current, ['genres' => [], 'credits' => [], 'recommends' => []]);

        foreach ($this->facts->genreRecordsOf($current) as $row) {
            $found[(int) $row['title_id']]['genres'][] = (int) $row['tmdb_id'];
        }

        foreach ($this->facts->creditRecordsOf($current) as $row) {
            $found[(int) $row['title_id']]['credits'][] = [
                'tmdbId' => (int) $row['tmdb_id'],
                'role'   => (string) $row['role'],
                // The billing position only means something for an actor.
                'order'  => $row['role'] === 'actor' && $row['position'] !== null ? (int) $row['position'] : null,
            ];
        }

        foreach ($this->facts->recommendationsOfTitles($current) as $row) {
            $found[(int) $row['title_id']]['recommends'][] = (int) $row['tmdb_id'];
        }

        return $found;
    }

    /**
     * Genres and original language of many movies and shows at once, for counting.
     *
     * @param list<int> $titleIds
     *
     * @return array{genres: array<int, list<string>>, languages: array<int, string>} by title id
     */
    public function factsOf(array $titleIds): array
    {
        $current = $this->catalog->matched($titleIds);

        return [
            'genres'    => $this->facts->genresOfTitles($current),
            'languages' => $this->facts->languagesOfTitles($current),
        ];
    }

    /**
     * @param TitleSubquery|null $titles the catalog's statement of titles with current metadata; null for none
     *
     * @return array<string, int> how many of these titles were made in each language, by code, most first
     */
    public function languagesAmong(?TitleSubquery $titles): array
    {
        return $titles === null ? [] : $this->facts->languagesAmong($titles);
    }

    /**
     * @return list<int> titles made in this language; whether that is current is the caller's filter
     */
    public function titlesInLanguage(string $language): array
    {
        return preg_match('/^[a-z]{2,3}$/D', $language) === 1 ? $this->facts->titlesInLanguage($language) : [];
    }

    /**
     * A credited person, with the titles whose current metadata names them. Whether the reader
     * may see those titles is the caller's filter.
     *
     * @return array{
     *     id: int, name: string, photo: string|null, biography: string|null, birthday: string|null,
     *     deathday: string|null, placeOfBirth: string|null, tmdbId: int, imdbId: string|null,
     *     credits: array<int, list<array{role: string, character: string|null}>>,
     *     filmography: list<array{kind: string, name: string, year: int|null, role: string, character: string|null, poster: string|null, episodes: int|null, titleId: int|null}>|null
     * }|null `credits` by title id; `filmography` is every movie and show TMDB credits them in, the
     *        newest first (null until TMDB was asked), `poster` the file name of a TMDB cover and
     *        `titleId` the matched title on this server that the entry is, if any
     */
    public function person(int $personId, string $locale): ?array
    {
        $row = $this->facts->person($personId);

        if ($row === null) {
            return null;
        }

        $credits = [];

        foreach ($this->facts->creditsOfPerson($personId) as $credit) {
            $credits[$credit['title_id']][] = ['role' => $credit['role'], 'character' => $credit['character_name']];
        }

        $credits     = array_intersect_key($credits, array_flip($this->catalog->matched(array_keys($credits))));
        $biographies = json_decode((string) ($row['biographies'] ?? ''), true);
        $biographies = is_array($biographies) ? $biographies : [];
        // The reader's language, else the one titles are described in, else English, else any: a
        // biography in another language says more than none (TMDB has few in most languages).
        $biography   = $biographies[strtolower(substr($locale, 0, 2))] ?? $biographies[$this->language] ?? $biographies['en'] ?? (array_values($biographies)[0] ?? null);

        return [
            'id'           => $personId,
            'name'         => (string) $row['name'],
            'photo'        => $this->photos([$personId])[$personId] ?? null,
            'biography'    => is_string($biography) && $biography !== '' ? $biography : null,
            'birthday'     => $row['birthday'] ?? null,
            'deathday'     => $row['deathday'] ?? null,
            'placeOfBirth' => $row['place_of_birth'] ?? null,
            'tmdbId'       => (int) $row['tmdb_id'],
            'imdbId'       => $row['imdb_id'] ?? null,
            'credits'      => $credits,
            'filmography'  => $this->filmography($row['filmography'] ?? null),
        ];
    }

    /**
     * @return list<array{kind: string, name: string, year: int|null, role: string, character: string|null, poster: string|null, episodes: int|null, titleId: int|null}>|null
     */
    private function filmography(mixed $stored): ?array
    {
        $rows = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_array($rows)) {
            return null;
        }

        $rows = array_values(array_filter($rows, static fn (mixed $row): bool => is_array($row)
            && in_array($row['kind'] ?? null, ['movie', 'show'], true) && is_int($row['id'] ?? null) && is_string($row['name'] ?? null)));
        $here = [];

        foreach ([TitleKind::Movie, TitleKind::Show] as $kind) {
            $records = array_values(array_unique(array_column(array_filter($rows, static fn (array $row): bool => $row['kind'] === $kind->value), 'id')));

            $here[$kind->value] = $this->catalog->ofRecords($kind, $records);
        }

        return array_map(static fn (array $row): array => [
            'kind'      => $row['kind'],
            'name'      => $row['name'],
            'year'      => is_int($row['year'] ?? null) ? $row['year'] : null,
            'role'      => in_array($row['role'] ?? null, ['actor', 'director', 'writer'], true) ? $row['role'] : 'actor',
            'character' => is_string($row['character'] ?? null) ? $row['character'] : null,
            'poster'    => is_string($row['poster'] ?? null) && TmdbMapper::isImagePath($row['poster']) ? ltrim($row['poster'], '/') : null,
            'episodes'  => is_int($row['episodes'] ?? null) ? $row['episodes'] : null,
            'titleId'   => $here[$row['kind']][$row['id']] ?? null,
        ], $rows);
    }

    /**
     * @param list<int> $personIds
     *
     * @return array<int, string> address on this server of the photograph, by person id, for those who have one
     */
    private function photos(array $personIds): array
    {
        return array_map(static fn (int $id): string => '/images/' . $id, $this->images?->ofPeople($personIds) ?? []);
    }

    /**
     * @param TitleSubquery|null $titles the catalog's statement of titles with current metadata; null for none
     *
     * @return array<int, string> genres found among these titles, by genre id, by name
     */
    public function genresAmong(?TitleSubquery $titles): array
    {
        return $titles === null ? [] : $this->facts->genresAmong($titles);
    }

    /**
     * @param TitleSubquery|null $titles the catalog's statement of titles with current metadata; null for none
     *
     * @return array<int, array{name: string, count: int}> by genre id: how many of these titles have it
     */
    public function genreSizes(?TitleSubquery $titles): array
    {
        return $titles === null ? [] : $this->facts->genreSizes($titles);
    }

    /**
     * @return list<int> titles that were given the genre; whether that is current is the caller's filter
     */
    public function titlesWithGenre(int $genreId): array
    {
        return $this->facts->titlesWithGenre($genreId);
    }

    /**
     * @return array<int, string> by genre id
     */
    public function genresOf(int $titleId): array
    {
        return $this->catalog->matched([$titleId]) === [] ? [] : $this->facts->genresOf($titleId);
    }

    /**
     * @param int|null $photographed how many of the leading actors get the address of their photograph; null for none
     *
     * @return array{actors: list<array{id: int, name: string, character: string|null, photo: string|null}>, directors: list<string>}
     */
    public function creditsOf(int $titleId, ?int $photographed = null): array
    {
        $credits = ['actors' => [], 'directors' => []];

        foreach ($this->catalog->matched([$titleId]) === [] ? [] : $this->facts->creditsOf($titleId) as $row) {
            if ($row['role'] === 'actor') {
                $credits['actors'][] = ['id' => (int) $row['person_id'], 'name' => $row['name'], 'character' => $row['character_name'], 'photo' => null];
            } elseif ($row['role'] === 'director') {
                $credits['directors'][] = $row['name'];
            }
        }

        if ($photographed !== null) {
            $photos = $this->photos(array_column(array_slice($credits['actors'], 0, $photographed), 'id'));

            foreach ($credits['actors'] as $index => $actor) {
                $credits['actors'][$index]['photo'] = $photos[$actor['id']] ?? null;
            }
        }

        return $credits;
    }

    /**
     * Actors meant by a typed name (BRW-02), with the titles whose metadata
     * names them.
     *
     * @return list<array{name: string, titles: list<int>}> closest first
     */
    public function actors(string $text, int $limit, bool $typos = true): array
    {
        $text = trim(mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, self::MAX_SEARCH));

        if (mb_strlen($text) < 2) {
            return [];
        }

        $found = $this->facts->actors($text, $limit, $typos);
        $ids   = $found === [] ? [] : $this->catalog->matched(array_values(array_unique(array_merge(...array_column($found, 'titles')))));
        $ids   = array_flip($ids);

        return array_values(array_filter(array_map(static fn (array $actor): array => [
            'name'   => $actor['name'],
            'titles' => array_values(array_filter($actor['titles'], static fn (int $id): bool => isset($ids[$id]))),
        ], $found), static fn (array $actor): bool => $actor['titles'] !== []));
    }
}
