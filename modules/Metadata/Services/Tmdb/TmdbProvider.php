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
    private readonly string $region;

    public function __construct(
        private readonly TmdbClient $client,
        private readonly Metadata $config,
        private readonly TmdbMapper $mapper = new TmdbMapper(),
    ) {
        if (preg_match('/^[a-z]{2}(?:-([A-Z]{2}))?$/D', $config->language, $parts) !== 1) {
            throw new InvalidArgumentException('Metadata language must look like "en" or "en-US".');
        }

        // Content ratings are per country.
        $this->region = $parts[1] ?? 'US';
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
        $data = $this->fetch("movie/{$movieId}", ['append_to_response' => 'credits,release_dates']);

        return $this->mapper->movie($data, $this->region, $this->now());
    }

    public function collection(int $collectionId): CollectionDetails
    {
        return $this->mapper->collection($this->fetch("collection/{$collectionId}"), $this->now());
    }

    public function show(int $showId): ShowDetails
    {
        $data = $this->fetch("tv/{$showId}", ['append_to_response' => 'aggregate_credits,content_ratings']);

        return $this->mapper->show($data, $this->region, $this->now());
    }

    public function season(int $showId, int $seasonNumber): SeasonDetails
    {
        $data = $this->fetch("tv/{$showId}/season/{$seasonNumber}");

        return $this->mapper->season($data, $showId, $this->now());
    }

    public function episode(int $showId, int $seasonNumber, int $episodeNumber): EpisodeDetails
    {
        $data = $this->fetch("tv/{$showId}/season/{$seasonNumber}/episode/{$episodeNumber}");

        return $this->mapper->episode($data, $showId, $this->now());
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

    private function now(): Time
    {
        return Time::now('UTC');
    }
}
