<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\TitleState;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Catalog\Services\TitleListing;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\TitleFacts;

/**
 * The list of movies or of shows as one profile filters and sorts it (BRW-03,
 * BRW-04), and "Surprise me" on it (BRW-07).
 */
class TitleList
{
    private const SURPRISE_BATCH = 100;

    public function __construct(
        private readonly CatalogBrowser $browser,
        private readonly Catalog $catalog,
        private readonly StateOverview $states,
        private readonly TitleFacts $facts,
    ) {
    }

    public function page(
        Actor $actor,
        int $profileId,
        TitleKind $kind,
        ListFilters $filters,
        int $perPage = CatalogBrowser::PAGE_SIZE,
    ): TitleListing {
        return $this->browser->page($actor, $this->query($profileId, $kind, $filters), $filters->page, $perPage);
    }

    /**
     * The genres of the movies or shows the account may see.
     *
     * @return array<int, string> name by genre id
     */
    public function genres(Actor $actor, TitleKind $kind): array
    {
        return $this->facts->genresAmong($this->browser->matchedIds($actor, $kind));
    }

    /**
     * What the filters offer to choose from.
     *
     * @return array{libraries: array<int, string>, years: list<int>, genres: array<int, string>, languages: list<string>,
     *               resolutions: list<string>, audio: list<string>, subtitles: list<string>}
     */
    public function choices(Actor $actor, TitleKind $kind): array
    {
        $libraries = [];

        foreach ($this->browser->libraries($actor, $kind) as $library) {
            $libraries[$library->id] = $library->name;
        }

        return [
            'libraries' => $libraries,
            'years'     => $this->browser->years($actor, $kind),
            'genres'    => $this->genres($actor, $kind),
            // Only worth choosing when the library holds more than one.
            'languages' => array_keys($this->facts->languagesAmong($this->browser->matchedIds($actor, $kind))),
        ] + $this->browser->streamChoices($actor, $kind);
    }

    /**
     * A random title among those matching the filters that the profile has not
     * started and that can be played now.
     *
     * @return int|null null when there is none
     */
    public function surprise(Actor $actor, int $profileId, TitleKind $kind, ListFilters $filters): ?int
    {
        // Only unwatched ones: a filter that asks for others leaves nothing.
        if ($filters->state !== null && $filters->state !== WatchState::Unwatched) {
            return null;
        }

        $wanted = new ListFilters(
            $filters->text,
            WatchState::Unwatched,
            $filters->libraryId,
            $filters->year,
            $filters->genreId,
            streams: $filters->streams,
            language: $filters->language,
        );
        $candidates = $this->browser->shuffled($actor, $this->query($profileId, $kind, $wanted, true));

        foreach (array_chunk($candidates, self::SURPRISE_BATCH) as $batch) {
            $playable = $this->playable($kind, $batch);

            foreach ($batch as $id) {
                if (isset($playable[$id])) {
                    return $id;
                }
            }
        }

        return null;
    }

    /**
     * @param list<int> $ids movies or shows
     *
     * @return array<int, true> those with a file that is present
     */
    private function playable(TitleKind $kind, array $ids): array
    {
        $owner = array_combine($ids, $ids);

        if ($kind === TitleKind::Show) {
            $owner = array_column($this->catalog->episodeOutline($ids), 'show', 'id');
        }

        $found = [];

        foreach ($this->catalog->filesByTitle(array_keys($owner)) as $id => $files) {
            if (array_filter($files, static fn (TitleFile $f): bool => $f->file->status === 'present') !== []) {
                $found[$owner[$id]] = true;
            }
        }

        return $found;
    }

    /**
     * The titles TMDB's facts leave when a genre or a language is asked for; null when neither is.
     *
     * @return list<int>|null
     */
    private function byFacts(ListFilters $filters): ?array
    {
        $genre    = $filters->genreId === null ? null : $this->facts->titlesWithGenre($filters->genreId);
        $language = $filters->language === null ? null : $this->facts->titlesInLanguage($filters->language);

        return $genre !== null && $language !== null ? array_values(array_intersect($genre, $language)) : ($genre ?? $language);
    }

    private function query(int $profileId, TitleKind $kind, ListFilters $filters, bool $enabledOnly = false): BrowseQuery
    {
        $only   = null;
        $except = [];
        $ranks  = [];

        if ($filters->state !== null || $filters->sort === BrowseSort::Ranked) {
            $played = $this->states->played($profileId);

            if ($filters->state === WatchState::Unwatched) {
                $except = array_keys(array_filter($played, static fn (TitleState $s): bool => $s->state !== WatchState::Unwatched));
            } elseif ($filters->state !== null) {
                $only = array_keys(array_filter($played, static fn (TitleState $s): bool => $s->state === $filters->state));
            }

            if ($filters->sort === BrowseSort::Ranked) {
                foreach ($played as $id => $state) {
                    if ($state->lastPlayedAt !== null) {
                        $ranks[$id] = $state->lastPlayedAt->format('Y-m-d H:i:s.uP');
                    }
                }
            }
        }

        return new BrowseQuery(
            [$kind],
            $filters->libraryId,
            $enabledOnly,
            $filters->year,
            $filters->text,
            $only,
            $except,
            $this->byFacts($filters),
            $filters->sort,
            $filters->reverse,
            $ranks,
            $filters->streams,
        );
    }
}
