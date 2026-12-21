<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * A title that may be suggested, with what the score reads of it.
 */
final readonly class CandidateInput
{
    /**
     * @param list<int>          $genreIds
     * @param list<PersonCredit> $credits          of the profile's top people only
     * @param int|null           $collectionTmdbId the collection it is a missing part of, if any
     */
    public function __construct(
        public string $kind,
        public int $tmdbId,
        public array $genreIds,
        public array $credits,
        public ?float $rating,
        public ?int $votes,
        public ?int $collectionTmdbId,
    ) {
    }

    public function key(): string
    {
        return $this->kind . ':' . $this->tmdbId;
    }
}
