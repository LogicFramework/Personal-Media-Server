<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

/**
 * One <episodedetails> of an episode NFO; a file holding several episodes has several.
 */
final readonly class NfoEpisode
{
    public function __construct(
        public ?int $season,
        public ?int $episode,
        public ?string $title = null,
    ) {
    }
}
