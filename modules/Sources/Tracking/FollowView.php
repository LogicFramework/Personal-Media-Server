<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

/**
 * What a profile sees of one followed show (EXTERNAL-SOURCES §9): every expected
 * episode with its status and watch state, the next one to watch, what is new since
 * the last one watched and the gaps. Built from the data on each reading.
 */
final class FollowView
{
    /**
     * @param list<EpisodeLine> $episodes            in viewing order
     * @param list<EpisodeLine> $newSinceLastWatched not watched, dated after the last watched episode
     * @param list<EpisodeLine> $gaps                missing episodes that lie before an episode in the library
     */
    public function __construct(
        public readonly int $seriesId,
        public readonly string $name,
        public readonly array $episodes,
        public readonly ?EpisodeLine $next,
        public readonly array $newSinceLastWatched,
        public readonly array $gaps,
    ) {
    }
}
