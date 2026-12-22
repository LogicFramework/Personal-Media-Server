<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

use Modules\Catalog\Services\AgeRatings;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\AgeLimit;
use Modules\Library\Services\LibraryAccess;
use Modules\Metadata\Services\CandidateFacts;

/**
 * Which titles the server does not have an account may be shown under its highest age rating
 * (PRO-05). A title TMDB was not asked about yet is not "unrated": nobody knows, so it stays out.
 */
class AgeGate
{
    public function __construct(
        private readonly LibraryAccess $access,
        private readonly CandidateFacts $candidates,
        private readonly CatalogMetadata $catalog,
    ) {
    }

    /** The account's limit; null for none. Administrators are never limited. */
    public function limitOf(Actor $actor): ?AgeLimit
    {
        return $this->access->ageLimit($actor);
    }

    /** A limit as it is stored with the list built under it; empty for none. */
    public static function key(?AgeLimit $limit): string
    {
        return $limit === null ? '' : $limit->maxAge . ($limit->unrated ? '+unrated' : '');
    }

    /**
     * @param list<string> $keys "movie:603"
     *
     * @return array<string, bool|null> by key: whether the limit allows the title, null while its
     *                                  rating is not known
     */
    public function verdicts(?AgeLimit $limit, array $keys): array
    {
        if ($limit === null || $keys === []) {
            return array_fill_keys($keys, true);
        }

        $split   = array_map(SuggestionBuilder::split(...), $keys);
        $ratings = $this->candidates->contentRatings($split);
        $here    = [];

        // The server may have it where the account cannot see, with a rating corrected by hand.
        foreach (['movie', 'show'] as $kind) {
            $ids         = array_map(static fn (array $key): int => $key[1], array_filter($split, static fn (array $key): bool => $key[0] === $kind));
            $here[$kind] = $this->catalog->ratingAgesOfRecords(TitleKind::from($kind), array_values($ids));
        }

        $found = [];

        foreach ($keys as $index => $key) {
            [$kind, $id] = $split[$index];

            foreach ($here[$kind][$id] ?? [] as $age) {
                if (! $limit->allows($age)) {
                    $found[$key] = false;

                    continue 2;
                }
            }

            $rating      = $ratings[$key] ?? null;
            $found[$key] = $rating === null ? null : $limit->allows(AgeRatings::age($rating['label'], $rating['country']));
        }

        return $found;
    }

    /**
     * @param list<string> $keys "movie:603"
     *
     * @return list<string> those the account may be shown, in the same order
     */
    public function allowed(Actor $actor, array $keys): array
    {
        $verdicts = $this->verdicts($this->limitOf($actor), $keys);

        return array_values(array_filter($keys, static fn (string $key): bool => $verdicts[$key] === true));
    }
}
