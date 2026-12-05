<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use InvalidArgumentException;

final readonly class Episode
{
    public const SPECIALS_SEASON = 0;

    /**
     * @param list<int> $fileIds present media files that play this episode; episodes of a
     *                           multi-episode file share an id, a missing episode has none
     */
    public function __construct(
        public int $titleId,
        public int $seasonNumber,
        public int $episodeNumber,
        public array $fileIds = [],
    ) {
        if ($seasonNumber < 0 || $episodeNumber < 0) {
            throw new InvalidArgumentException('Season and episode numbers cannot be negative.');
        }
    }

    public function isSpecial(): bool
    {
        return $this->seasonNumber === self::SPECIALS_SEASON;
    }

    public function isPlayable(): bool
    {
        return $this->fileIds !== [];
    }
}
