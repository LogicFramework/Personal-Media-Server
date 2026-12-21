<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Tmdb;

use CodeIgniter\I18n\Time;
use InvalidArgumentException;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Data\CollectionDetails;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\PersonDetails;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\SeasonDetails;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Services\MetadataProvider;

/**
 * TMDB v3 implementation of MetadataProvider.
 */
class TmdbProvider implements MetadataProvider
{
    /** Parts of the same answer that cost no request of their own. */
    private const EXTRAS = 'videos,images,recommendations,translations';

    /** @var list<string> whose content rating is kept: the configured country, then the United States */
    private readonly array $ratingCountries;

    /** The language the answers are asked in, without the region ("en"). */
    private readonly string $spoken;

    /** Pages of a change list read at most: one day of movies is about a hundred. */
    private const CHANGE_PAGES = 400;

    public function __construct(
        private readonly TmdbClient $client,
        private readonly Metadata $config,
        private readonly TmdbMapper $mapper = new TmdbMapper(),
    ) {
        if (preg_match('/^[a-z]{2}(?:-([A-Z]{2}))?$/D', $config->language, $parts) !== 1) {
            throw new InvalidArgumentException('Metadata language must look like "en" or "en-US".');
        }

        // Content ratings are per country (PRO-05).
        $country               = $config->ratingCountry($parts[1] ?? null);
        $this->ratingCountries = array_values(array_unique([$country, 'US']));
        $this->spoken = substr($config->language, 0, 2);
    }

    public function searchMovies(string $query, ?int $year = null): array
    {
        return $this->search(TitleKind::Movie, 'search/movie', $query, 'primary_release_year', $year);
    }

    public function searchShows(string $query, ?int $year = null): array
    {
        return $this->search(TitleKind::Show, 'search/tv', $query, 'first_air_date_year', $year);
    }

    public function movie(int $movieId): MovieDetails
    {
        $data = $this->fetch("movie/{$movieId}", ['append_to_response' => 'credits,release_dates,' . self::EXTRAS] + $this->spokenChoices());

        return $this->mapper->movie($data, $this->ratingCountries, $this->now(), $this->spoken, $this->config->translationLocales());
    }

    public function collection(int $collectionId): CollectionDetails
    {
        return $this->mapper->collection($this->fetch("collection/{$collectionId}"), $this->now());
    }

    public function show(int $showId): ShowDetails
    {
        $data = $this->fetch("tv/{$showId}", ['append_to_response' => 'aggregate_credits,content_ratings,external_ids,' . self::EXTRAS] + $this->spokenChoices());

        return $this->mapper->show($data, $this->ratingCountries, $this->now(), $this->spoken, $this->config->translationLocales());
    }

    public function season(int $showId, int $seasonNumber, ?string $language = null): SeasonDetails
    {
        $path = "tv/{$showId}/season/{$seasonNumber}";
        $data = $language === null ? $this->fetch($path) : $this->client->get($path, ['language' => $language]);

        return $this->mapper->season($data, $showId, $this->now());
    }

    public function episode(int $showId, int $seasonNumber, int $episodeNumber): EpisodeDetails
    {
        $data = $this->fetch("tv/{$showId}/season/{$seasonNumber}/episode/{$episodeNumber}");

        return $this->mapper->episode($data, $showId, $this->now());
    }

    public function person(int $personId): PersonDetails
    {
        $data = $this->fetch("person/{$personId}", ['append_to_response' => 'translations,combined_credits']);

        return $this->mapper->person($data, $this->now(), $this->spoken, $this->config->translationLocales());
    }

    public function names(TitleKind $kind, int $id): array
    {
        $path = ($kind === TitleKind::Movie ? 'movie/' : 'tv/') . $id;

        return $this->mapper->names($this->fetch($path, ['append_to_response' => 'alternative_titles,translations']));
    }

    public function byImdbId(TitleKind $kind, string $imdbId): ?SearchResult
    {
        if (preg_match('/^tt\d{5,12}$/D', $imdbId) !== 1) {
            return null;
        }

        return $this->find($kind, $imdbId, 'imdb_id');
    }

    public function byTvdbId(TitleKind $kind, int $tvdbId): ?SearchResult
    {
        return $tvdbId > 0 ? $this->find($kind, (string) $tvdbId, 'tvdb_id') : null;
    }

    private function find(TitleKind $kind, string $id, string $source): ?SearchResult
    {
        $data = $this->fetch("find/{$id}", ['external_source' => $source]);
        $rows = $data[$kind === TitleKind::Movie ? 'movie_results' : 'tv_results'] ?? null;

        return $this->mapper->searchResults(['results' => is_array($rows) ? $rows : []], $kind, $this->now())[0] ?? null;
    }

    public function changedIds(TitleKind $kind, string $from, string $to): array
    {
        $path = $kind === TitleKind::Movie ? 'movie/changes' : 'tv/changes';
        $ids  = [];
        $page = 1;

        do {
            $found = $this->mapper->changes($this->client->get($path, ['start_date' => $from, 'end_date' => $to, 'page' => $page]));
            array_push($ids, ...$found['ids']);
        } while (++$page <= min($found['pages'], self::CHANGE_PAGES));

        return array_values(array_unique($ids));
    }

    public function imageUrl(string $path, ImageKind $kind): string
    {
        if (! TmdbMapper::isImagePath($path)) {
            throw new InvalidArgumentException('Not a TMDB image path.');
        }

        // TMDB does not resize SVG files.
        $size = str_ends_with($path, '.svg') ? 'original' : $kind->size();

        return rtrim($this->config->imageBaseUrl, '/') . '/' . $size . $path;
    }

    /**
     * Only the first result page is read; a title that is not on it needs a manual search.
     *
     * @return list<SearchResult>
     */
    private function search(TitleKind $kind, string $path, string $query, string $yearParameter, ?int $year): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $parameters = ['query' => $query, 'include_adult' => 'false', 'page' => 1];

        if ($year !== null) {
            $parameters[$yearParameter] = $year;
        }

        return $this->mapper->searchResults($this->fetch($path, $parameters), $kind, $this->now());
    }

    /**
     * @param array<string, int|string> $query
     *
     * @return array<array-key, mixed>
     */
    private function fetch(string $path, array $query = []): array
    {
        return $this->client->get($path, ['language' => $this->config->language] + $query);
    }

    /**
     * Which pictures and videos the appended lists hold: those of the language asked for,
     * English ones and, for pictures, those without words.
     *
     * @return array<string, string>
     */
    private function spokenChoices(): array
    {
        $spoken = array_unique([$this->spoken, 'en']);

        return [
            'include_image_language' => implode(',', [...$spoken, 'null']),
            'include_video_language' => implode(',', $spoken),
        ];
    }

    private function now(): Time
    {
        return Time::now('UTC');
    }
}
