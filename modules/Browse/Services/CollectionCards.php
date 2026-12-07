<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\StateOverview;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\CollectionEntry;

/**
 * Turns collections into cards. A collection is as watched as its movies are:
 * watched when all of them are, unwatched when none was started.
 */
class CollectionCards
{
    public function __construct(
        private readonly Artwork $artwork,
        private readonly StateOverview $states,
    ) {
    }

    /**
     * @param list<CollectionEntry> $entries the account may see
     *
     * @return list<CollectionCard> in the order given
     */
    public function of(int $profileId, array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $movies  = array_merge(...array_map(static fn (CollectionEntry $e): array => $e->movieIds, $entries));
        $states  = $this->states->of($profileId, $movies, []);
        $posters = $this->artwork->collectionUrls(array_map(static fn (CollectionEntry $e): int => $e->collection->id, $entries), Artwork::POSTER);

        return array_map(static function (CollectionEntry $entry) use ($states, $posters): CollectionCard {
            $of      = array_map(static fn (int $id): WatchState => $states[$id]->state, $entry->movieIds);
            $watched = count(array_filter($of, static fn (WatchState $s): bool => $s === WatchState::Watched));

            return new CollectionCard(
                $entry->collection->id,
                $entry->collection->name,
                count($of),
                $watched,
                '/collections/' . $entry->collection->id,
                $posters[$entry->collection->id] ?? null,
                match (true) {
                    $of !== [] && $watched === count($of) => WatchState::Watched,
                    $of === array_fill(0, count($of), WatchState::Unwatched) => WatchState::Unwatched,
                    default => WatchState::Partial,
                },
            );
        }, $entries);
    }
}
