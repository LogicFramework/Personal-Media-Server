<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\TitleKind;

/**
 * A movie, show or episode as a list shows it, with the profile's state.
 */
final readonly class Card
{
    /**
     * @param string      $name        of the movie or show
     * @param string      $url         the page of the title
     * @param int|null    $percent     watched share of a partly watched movie or episode
     * @param int|null    $minutesLeft of the same
     * @param int|null    $remaining   episodes of a show still to be watched
     * @param int|null    $playFileId  the file a quick play opens; null when nothing is offered
     * @param string|null $episode     "S1 · E2" and the like, for an episode
     * @param int|null    $dismissId   the movie or show to take off "Continue watching"; null elsewhere
     * @param int         $positionMs  where a partly watched movie or episode resumes; 0 otherwise
     * @param int|null    $seasonNumber  of an episode in "Continue watching"
     * @param int|null    $episodeNumber of the same
     * @param string|null $rating      the content rating as shown, such as "PG-13" (PRO-05)
     */
    public function __construct(
        public int $id,
        public TitleKind $kind,
        public string $name,
        public ?int $year,
        public string $url,
        public ?string $poster = null,
        public WatchState $state = WatchState::Unwatched,
        public ?int $percent = null,
        public ?int $minutesLeft = null,
        public ?int $remaining = null,
        public ?int $durationMs = null,
        public ?string $resolution = null,
        public ?int $playFileId = null,
        public ?string $episode = null,
        public ?int $dismissId = null,
        public int $positionMs = 0,
        public ?int $seasonNumber = null,
        public ?int $episodeNumber = null,
        public ?string $rating = null,
    ) {
    }

    /**
     * @return array{int|null, int|null} percent watched and minutes left
     */
    public static function position(int $positionMs, ?int $durationMs): array
    {
        if ($positionMs <= 0 || $durationMs === null || $durationMs <= 0) {
            return [null, null];
        }

        return [
            max(1, min(99, (int) round($positionMs * 100 / $durationMs))),
            max(1, (int) ceil(($durationMs - $positionMs) / 60000)),
        ];
    }
}
