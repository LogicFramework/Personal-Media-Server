<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use Modules\Metadata\Data\CollectionDetails;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\SeasonDetails;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Exceptions\MetadataException;

/**
 * Source of movie and TV metadata. Every record carries the time it was fetched
 * so that expiry can be enforced (MET-04). Meant to be called from CLI workers.
 */
interface MetadataProvider
{
    /**
     * @return list<SearchResult>
     *
     * @throws MetadataException
     */
    public function searchMovies(string $query, ?int $year = null): array;

    /**
     * @return list<SearchResult>
     *
     * @throws MetadataException
     */
    public function searchShows(string $query, ?int $year = null): array;

    /**
     * @throws MetadataException
     */
    public function movie(int $movieId): MovieDetails;

    /**
     * The record of a movie collection, as "belongs_to_collection" of a movie names it.
     *
     * @throws MetadataException
     */
    public function collection(int $collectionId): CollectionDetails;

    /**
     * @throws MetadataException
     */
    public function show(int $showId): ShowDetails;

    /**
     * Season 0 holds the specials.
     *
     * @throws MetadataException
     */
    public function season(int $showId, int $seasonNumber): SeasonDetails;

    /**
     * @throws MetadataException
     */
    public function episode(int $showId, int $seasonNumber, int $episodeNumber): EpisodeDetails;

    /**
     * Where a worker downloads an image from. Never send this URL to a browser (MET-02).
     */
    public function imageUrl(string $path, ImageKind $kind): string;
}
