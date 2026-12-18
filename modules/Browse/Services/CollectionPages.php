<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\CollectionEntry;
use Modules\Library\Services\Actor;

/**
 * What the page of a collection holds: its movies, in release order, as cards
 * that play at once, and the one to go on with.
 */
class CollectionPages
{
    public function __construct(
        private readonly CatalogCollections $collections,
        private readonly Cards $cards,
        private readonly CollectionCards $summary,
        private readonly Artwork $artwork,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(Actor $actor, int $profileId, CollectionEntry $entry): array
    {
        $id    = $entry->collection->id;
        $cards = $this->cards->of($actor, $profileId, $this->collections->movies($actor, $id), true);
        $next  = null;

        // The first movie not watched to the end that can be played.
        foreach ($cards as $card) {
            if ($card->state !== WatchState::Watched && $card->playFileId !== null) {
                $next = $card;

                break;
            }
        }

        return [
            'collection' => $entry->collection,
            'summary'    => $this->summary->of($profileId, [$entry])[0],
            'cards'      => $cards,
            // Released parts that are not on the server, as TMDB lists the collection.
            'missing'    => $this->collections->missingParts($id),
            'next'       => $next,
            'poster'     => $this->artwork->collectionUrls([$id], Artwork::POSTER)[$id] ?? null,
            'backdrop'   => $this->artwork->collectionUrls([$id], Artwork::BACKDROP)[$id] ?? null,
        ];
    }
}
