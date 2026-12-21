<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use Modules\Metadata\Data\CollectionDetails;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\PersonDetails;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\SeasonDetails;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Data\TitleKind;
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
     * @param string|null $language another language than the configured one ("ro"), for its names and summaries
     *
     * @throws MetadataException
     */
    public function season(int $showId, int $seasonNumber, ?string $language = null): SeasonDetails;

    /**
     * @throws MetadataException
     */
    public function person(int $personId): PersonDetails;

    /**
     * Every name the source knows a movie or show by, translated and alternative ones included.
     *
     * @return list<string>
     *
     * @throws MetadataException
     */
    public function names(TitleKind $kind, int $id): array;

    /**
     * The movie or show an IMDb id ("tt0133093") stands for, or null.
     *
     * @throws MetadataException
     */
    public function byImdbId(TitleKind $kind, string $imdbId): ?SearchResult;

    /**
     * The movie or show a TheTVDB number stands for, or null (REC-08).
     *
     * @throws MetadataException
     */
    public function byTvdbId(TitleKind $kind, int $tvdbId): ?SearchResult;

    /**
     * The ids of the movies or shows whose record changed between two days (`YYYY-MM-DD`,
     * at most 14 days apart).
     *
     * @return list<int>
     *
     * @throws MetadataException
     */
    public function changedIds(TitleKind $kind, string $from, string $to): array;

    /**
     * @throws MetadataException
     */
    public function episode(int $showId, int $seasonNumber, int $episodeNumber): EpisodeDetails;

    /**
     * Where a worker downloads an image from. Never send this URL to a browser (MET-02).
     */
    public function imageUrl(string $path, ImageKind $kind): string;
}
