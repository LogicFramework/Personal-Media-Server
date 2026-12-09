<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

use DateTimeImmutable;

/**
 * One expected episode as one profile sees it: what is known about it, derived at
 * the moment of reading, and the profile's own watch state.
 */
final class EpisodeLine
{
    public const UPCOMING        = 'upcoming';
    public const NEWLY_PUBLISHED = 'newly_published';
    public const MISSING         = 'missing';
    public const AVAILABLE       = 'available';

    public const UNWATCHED = 'unwatched';
    public const PARTIAL   = 'partial';
    public const WATCHED   = 'watched';

    public function __construct(
        public readonly int $season,
        public readonly int $episode,
        public readonly string $status,
        public readonly string $watch,
        /** When the episode aired or was published: the source's date when it has one, else the library's. */
        public readonly ?DateTimeImmutable $date,
        public readonly ?int $titleId,
        /** The episode's page on the source: where it is watched when it is not in the library. */
        public readonly ?string $pageUrl = null,
    ) {
    }

    public function code(): string
    {
        return sprintf('S%02dE%02d', $this->season, $this->episode);
    }
}
