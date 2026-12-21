<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What another server (Jellyfin, Emby, Plex) says a person did with one movie or episode, already
 * matched to a title of this catalog (ADM-10).
 */
final readonly class ImportedViewing
{
    /**
     * @param bool                   $watched      the other server counts it as played
     * @param int                    $positionMs   where it stopped; 0 when not started or played
     * @param int|null               $durationMs   the other server's length of it; null when unknown
     * @param DateTimeImmutable|null $lastPlayedAt null when the other server does not say
     * @param int                    $playCount    how often the other server counted it played
     */
    public function __construct(
        public int $titleId,
        public bool $watched,
        public int $positionMs = 0,
        public ?int $durationMs = null,
        public ?DateTimeImmutable $lastPlayedAt = null,
        public int $playCount = 0,
    ) {
        if ($positionMs < 0 || $playCount < 0) {
            throw new InvalidArgumentException('Position and play count cannot be negative.');
        }
    }
}
