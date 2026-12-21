<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use Closure;
use DateTimeImmutable;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\CollectionTarget;
use Modules\Catalog\Services\MetadataState;
use Modules\Catalog\Services\MetadataTarget;
use Modules\Catalog\Services\SeasonTarget;
use Modules\Catalog\Services\TitleDetails;
use Modules\Catalog\Services\TitleKind as CatalogKind;
use Modules\Metadata\Data\CollectionPart;
use Modules\Metadata\Data\Credit;
use Modules\Metadata\Data\CreditRole;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\EpisodeDetails;
use Modules\Metadata\Data\ImageKind;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\ShowDetails;
use Modules\Metadata\Data\TitleExtras;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\Matching\MatchQuery;
use Modules\Metadata\Services\Matching\MatchResult;
use Modules\Metadata\Services\Matching\MatchStatus;
use Modules\Metadata\Services\Matching\ReviewReason;
use Modules\Metadata\Services\Matching\ScoredCandidate;
use Modules\Metadata\Services\Matching\TitleMatcher;
use Modules\Metadata\Services\MetadataProvider;
use Psr\Log\LoggerInterface;

/**
 * Looks up the waiting titles. Only a match the scorer accepts is applied
 * (REC-05); everything else is stored for a person to decide.
 *
 * A lookup that cannot be made changes nothing in the catalog (MET-06).
 */
class MetadataSync
{
    private const BATCH = 50;

    /** Candidates kept for review. */
    private const KEPT_CANDIDATES = 10;

    private const KEPT_ACTORS = 30;

    /** Credited people whose photograph is downloaded: those a title page shows. */
    private const PHOTOGRAPHED = 18;

    private const KEPT_RECOMMENDATIONS = 20;

    private const MAX_TEXT = 4000;

    public function __construct(
        private readonly CatalogMetadata $catalog,
        private readonly TitleMatcher $matcher,
        private readonly MetadataProvider $provider,
        private readonly MetadataRepository $metadata,
        private readonly ImageRepository $images,
        private readonly LoggerInterface $logger,
        private readonly int $refreshAfterDays,
        /** @var list<string> the other interface languages ("ro") whose episode texts are fetched too */
        private readonly array $translate = [],
    ) {
    }

    /**
     * Movies and shows first, then the seasons of the matched shows, then the
     * collections the movies belong to. What is getting old is fetched again (MET-04).
     *
     * @param Closure(): void $tick called before each lookup; may throw to stop
     *
     * @throws MetadataException when TMDB cannot be asked now; the rest stays waiting
     */
    public function run(Closure $tick): void
    {
        $this->each(
            fn (): array => $this->catalog->pending(self::BATCH, $this->refreshAfterDays),
            $this->title(...),
            $tick,
        );
        $this->each(
            fn (): array => $this->catalog->pendingSeasons(self::BATCH, $this->refreshAfterDays),
            $this->season(...),
            $tick,
        );
        $this->collections($tick);
    }

    /**
     * Handles batches until nothing new is waiting. Remembering what was handled
     * keeps a title that stays in the list from being asked about forever.
     *
     * @param Closure(): list<MetadataTarget|SeasonTarget> $next
     * @param Closure(MetadataTarget|SeasonTarget): void   $handle
     * @param Closure(): void                              $tick
     */
    private function each(Closure $next, Closure $handle, Closure $tick): void
    {
        $seen = [];

        while (($batch = array_filter($next(), static fn (object $t): bool => ! isset($seen[$t->id]))) !== []) {
            foreach ($batch as $target) {
                $tick();
                $seen[$target->id] = true;

                try {
                    $handle($target);
                } catch (RateLimitedException | ProviderUnavailableException $e) {
                    // To the back of the line, in case it is this one that fails.
                    $this->catalog->postpone($target->id);

                    throw $e;
                }
            }
        }
    }

    private function title(MetadataTarget $target): void
    {
        try {
            if ($target->tmdbId !== null) {
                $this->apply($target, $this->details($target->kind, $target->tmdbId), null);

                return;
            }

            $named = $this->named($target);

            // The files name the record themselves; nothing is left to guess.
            if ($named !== null) {
                $this->apply($target, $named, null);

                return;
            }

            $result = $this->matcher->match(new MatchQuery(
                $target->kind === CatalogKind::Movie ? TitleKind::Movie : TitleKind::Show,
                $target->name,
                $target->year,
            ));
            $accepted = $result->accepted();

            if ($accepted === null) {
                $this->leave($target, $result, $result->reason);
            } elseif ($this->catalog->isTaken($target, $accepted->id)) {
                $this->leave($target, $result, ReviewReason::Duplicate);
            } else {
                $this->apply($target, $this->details($target->kind, $accepted->id), $result);
            }
        } catch (NotFoundException | InvalidResponseException $e) {
            $this->logger->warning("Metadata of title {$target->id} failed: {$e->getMessage()}");
            $this->failed($target, $e);
        }
    }

    /**
     * The record the files of a title name (REC-08): the TMDB number of an NFO file, else an
     * IMDb id (of an NFO file, else written in a path), else for a show the TVDB number of its
     * tvshow.nfo. A record another title of the library has is not used, and an NFO number
     * TMDB does not know is passed over; the title is then searched for as usual.
     *
     * @throws MetadataException
     */
    private function named(MetadataTarget $target): MovieDetails|ShowDetails|null
    {
        $kind = $target->kind === CatalogKind::Movie ? TitleKind::Movie : TitleKind::Show;

        if ($target->nfoTmdbId !== null && ! $this->catalog->isTaken($target, $target->nfoTmdbId)) {
            try {
                return $this->details($target->kind, $target->nfoTmdbId);
            } catch (NotFoundException $e) {
                $this->logger->warning("The NFO record of title {$target->id} is not known: {$e->getMessage()}");
            }
        }

        $found = $target->imdbId === null ? null : $this->provider->byImdbId($kind, $target->imdbId);

        if ($found === null && $target->tvdbId !== null && $kind === TitleKind::Show) {
            $found = $this->provider->byTvdbId($kind, $target->tvdbId);
        }

        return $found === null || $this->catalog->isTaken($target, $found->id) ? null : $this->details($target->kind, $found->id);
    }

    /**
     * A title that is being refreshed keeps what it has while the answer is
     * merely unusable; when the record is gone, so is what came from it.
     */
    private function failed(MetadataTarget $target, MetadataException $why): void
    {
        if (! $target->refresh) {
            $this->catalog->settle($target, MetadataState::Failed);
        } elseif ($why instanceof NotFoundException) {
            $this->metadata->transaction(function () use ($target): void {
                $titles = $this->catalog->discard($target);
                $this->metadata->removeOfTitles($titles);
                $this->images->removeTmdbOfTitles($titles);
            });
        } else {
            $this->catalog->postpone($target->id, keepRequest: false);
        }
    }

    private function details(CatalogKind $kind, int $tmdbId): MovieDetails|ShowDetails
    {
        return $kind === CatalogKind::Movie ? $this->provider->movie($tmdbId) : $this->provider->show($tmdbId);
    }

    /**
     * @param MatchResult|null $result null when a person chose the record
     */
    private function apply(MetadataTarget $target, MovieDetails|ShowDetails $found, ?MatchResult $result): void
    {
        $details = new TitleDetails(
            $found->fetchedAt,
            $this->clipped($found->name),
            $this->clipped($found->originalName),
            $found instanceof MovieDetails ? $found->releaseDate : $found->firstAirDate,
            $found instanceof MovieDetails ? $found->runtimeMs : null,
            $this->clipped($found->overview),
            $found->rating,
            $this->clipped($found->contentRating),
            $found->id,
            $found->ratingCountry,
        );

        $this->metadata->transaction(function () use ($target, $found, $details, $result): void {
            if (! $this->catalog->apply($target, $details)) {
                return;
            }

            $this->metadata->saveMatch(
                $target->id,
                MatchStatus::Matched->value,
                null,
                $result?->candidates[0]->score,
                $result === null ? [] : $this->candidates($result),
                $found->fetchedAt,
            );
            $this->metadata->replaceGenres($target->id, $found->genres, $found->fetchedAt);
            $kept   = $this->kept($found->credits);
            $photos = $this->metadata->replaceCredits($target->id, $kept, $found->fetchedAt);
            $this->metadata->saveExtras($target->id, $this->clippedExtras($found->extras), $found->fetchedAt);
            $this->images->want($target->id, ImageKind::Poster, $found->posterPath);
            $this->images->want($target->id, ImageKind::Backdrop, $found->backdropPath);
            $this->images->want($target->id, ImageKind::Logo, $found->extras->logoPath);

            // Only of those a page shows: the leading actors.
            foreach (array_slice($photos, 0, self::PHOTOGRAPHED, true) as $person => $path) {
                $this->images->wantForPerson($person, $path);
            }

            if ($found instanceof MovieDetails) {
                $this->collect($target->id, $found);
            }
        });
    }

    /** A movie belongs to the collection TMDB names, or to none; its pictures are asked for. */
    private function collect(int $movieId, MovieDetails $movie): void
    {
        $collection = $movie->collection;
        $id         = $this->catalog->placeInCollection(
            $movieId,
            $collection?->id,
            $this->clipped($collection?->name) ?? '',
            $movie->fetchedAt,
        );

        if ($id !== null && $collection !== null) {
            $this->images->wantForCollection($id, ImageKind::Poster, $collection->posterPath);
            $this->images->wantForCollection($id, ImageKind::Backdrop, $collection->backdropPath);
        }
    }

    /** Files a title for review, without anything of an earlier match. */
    private function leave(MetadataTarget $target, MatchResult $result, ?ReviewReason $reason): void
    {
        $status = $result->status === MatchStatus::NoCandidates ? MatchStatus::NoCandidates : MatchStatus::NeedsReview;

        $this->metadata->transaction(function () use ($target, $result, $reason, $status): void {
            $state = $status === MatchStatus::NoCandidates ? MetadataState::None : MetadataState::Review;

            if (! $this->catalog->settle($target, $state)) {
                return;
            }

            $this->metadata->saveMatch(
                $target->id,
                $status->value,
                $reason?->value,
                ($result->candidates[0] ?? null)?->score,
                $this->candidates($result),
                ($result->candidates[0] ?? null)?->result->fetchedAt ?? new \DateTimeImmutable(),
            );
            $this->metadata->replaceGenres($target->id, [], new \DateTimeImmutable());
            $this->metadata->replaceCredits($target->id, [], new \DateTimeImmutable());
            $this->metadata->removeExtras($target->id);
            $this->images->removeFromTmdb($target->id);
            $this->catalog->removeFromCollection($target->id);
        });
    }

    /**
     * The description of each collection a movie belongs to. A collection that
     * TMDB does not answer for keeps what it has and is asked again later.
     *
     * @param Closure(): void $tick
     */
    private function collections(Closure $tick): void
    {
        $seen = [];

        while (($batch = array_filter($this->catalog->pendingCollections(self::BATCH, $this->refreshAfterDays), static fn (CollectionTarget $t): bool => ! isset($seen[$t->id]))) !== []) {
            foreach ($batch as $target) {
                $tick();
                $seen[$target->id] = true;

                try {
                    $this->collection($target);
                } catch (RateLimitedException | ProviderUnavailableException $e) {
                    $this->catalog->postponeCollection($target->id);

                    throw $e;
                }
            }
        }
    }

    private function collection(CollectionTarget $target): void
    {
        try {
            $found = $this->provider->collection($target->tmdbId);
        } catch (NotFoundException | InvalidResponseException $e) {
            $this->logger->warning("Metadata of collection {$target->id} is not available: {$e->getMessage()}");
            $this->catalog->postponeCollection($target->id);

            return;
        }

        $this->metadata->transaction(function () use ($target, $found): void {
            $parts = array_map(fn (CollectionPart $part): array => [
                'tmdb_id'      => $part->id,
                'name'         => $this->clipped($part->name) ?? $part->name,
                'release_date' => $part->releaseDate,
            ], $found->parts);

            if (! $this->catalog->saveCollection($target->id, $this->clipped($found->name) ?? $found->name, $this->clipped($found->overview), $found->fetchedAt, $parts)) {
                return;
            }

            $this->images->wantForCollection($target->id, ImageKind::Poster, $found->posterPath);
            $this->images->wantForCollection($target->id, ImageKind::Backdrop, $found->backdropPath);
        });
    }

    private function season(SeasonTarget $target): void
    {
        $season = null;

        try {
            $season = $this->provider->season($target->showTmdbId, $target->number);
        } catch (NotFoundException | InvalidResponseException $e) {
            // Marked as looked up; a refresh asks again.
            $this->logger->warning("Metadata of season title {$target->id} is not available: {$e->getMessage()}");
        }

        $found = [];

        foreach ($season === null ? [] : $season->episodes as $episode) {
            $found[$episode->episodeNumber] = $episode;
        }

        $translated = $season === null ? [] : $this->translatedSeason($target);

        $this->metadata->transaction(function () use ($target, $season, $found, $translated): void {
            $applied = $this->catalog->applySeason(
                $target,
                $season === null ? null : new TitleDetails(
                    $season->fetchedAt,
                    releaseDate: $season->airDate,
                    overview: $this->clipped($season->overview),
                ),
                array_map($this->episodeDetails(...), $found),
            );

            if (! $applied) {
                return;
            }

            $this->images->want($target->id, ImageKind::Poster, $season?->posterPath);

            foreach ($target->episodes as $number => $id) {
                $this->images->want($id, ImageKind::Still, ($found[$number] ?? null)?->stillPath);
                $texts = [];

                foreach ($translated as $locale => $other) {
                    $episode = $other[$number] ?? null;
                    $same    = $found[$number] ?? null;

                    // TMDB answers in the default language where it has no translation: that is not one.
                    $name     = $episode?->name !== $same?->name ? $this->clipped($episode?->name) : null;
                    $overview = $episode?->overview !== $same?->overview ? $this->clipped($episode?->overview) : null;

                    if ($name !== null || $overview !== null) {
                        $texts[$locale] = ['name' => $name, 'overview' => $overview];
                    }
                }

                $this->metadata->replaceTranslations($id, $texts);
            }
        });
    }

    /**
     * The episodes of a season as the other interface languages name them: one request for each
     * language. A language TMDB cannot answer in now is left out; the next refresh asks again.
     *
     * @return array<string, array<int, EpisodeDetails>> by language, by episode number
     */
    private function translatedSeason(SeasonTarget $target): array
    {
        $translated = [];

        foreach ($this->translate as $locale) {
            try {
                foreach ($this->provider->season($target->showTmdbId, $target->number, $locale)->episodes as $episode) {
                    $translated[$locale][$episode->episodeNumber] = $episode;
                }
            } catch (NotFoundException | InvalidResponseException $e) {
                $this->logger->warning("Season title {$target->id} has no {$locale} texts: {$e->getMessage()}");
            }
        }

        return $translated;
    }

    private function clippedExtras(TitleExtras $extras): TitleExtras
    {
        $translations = [];

        foreach ($extras->translations as $locale => $texts) {
            $translations[$locale] = array_map($this->clipped(...), $texts);
        }

        return new TitleExtras(
            $this->clipped($extras->tagline),
            $extras->status,
            $extras->originalLanguage,
            $extras->originCountry,
            $extras->imdbId,
            $this->clipped($extras->network),
            $extras->nextAirDate,
            $extras->trailerKey,
            $extras->logoPath,
            array_slice($extras->recommendations, 0, self::KEPT_RECOMMENDATIONS),
            $translations,
            array_map(fn (CandidateRecord $record): CandidateRecord => new CandidateRecord(
                $record->kind,
                $record->tmdbId,
                (string) $this->clipped($record->name),
                $record->releaseDate,
                $record->posterPath,
                $this->clipped($record->overview),
                $record->genreIds,
                $record->rating,
                $record->votes,
                $record->originalLanguage,
            ), array_slice($extras->candidates, 0, self::KEPT_RECOMMENDATIONS)),
            $extras->votes,
        );
    }

    private function episodeDetails(EpisodeDetails $episode): TitleDetails
    {
        return new TitleDetails(
            $episode->fetchedAt,
            name: $this->clipped($episode->name),
            releaseDate: $episode->airDate,
            runtimeMs: $episode->runtimeMs,
            overview: $this->clipped($episode->overview),
            rating: $episode->rating,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function candidates(MatchResult $result): array
    {
        return array_map(fn (ScoredCandidate $c): array => [
            'tmdb_id'          => $c->result->id,
            'name'             => $this->clipped($c->result->name),
            'original_name'    => $this->clipped($c->result->originalName),
            'year'             => $c->result->year,
            'release_date'     => $c->result->releaseDate,
            'popularity'       => $c->result->popularity,
            'overview'         => $this->clipped($c->result->overview),
            'poster_path'      => $c->result->posterPath,
            'score'            => $c->score,
            'title_similarity' => $c->titleSimilarity,
        ], array_slice($result->candidates, 0, self::KEPT_CANDIDATES));
    }

    /**
     * Every director and writer, and the leading actors.
     *
     * @param list<Credit> $credits
     *
     * @return list<Credit>
     */
    private function kept(array $credits): array
    {
        $actors = array_filter($credits, static fn (Credit $c): bool => $c->role === CreditRole::Actor);
        usort($actors, static fn (Credit $a, Credit $b): int => $a->position <=> $b->position);

        return [
            ...array_slice($actors, 0, self::KEPT_ACTORS),
            ...array_filter($credits, static fn (Credit $c): bool => $c->role !== CreditRole::Actor),
        ];
    }

    private function clipped(?string $text): ?string
    {
        // Stored text holds no NUL bytes.
        $text = $text === null ? '' : trim(str_replace("\0", '', $text));

        return $text === '' ? null : mb_substr($text, 0, self::MAX_TEXT);
    }
}
