<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;
use Modules\Activity\Services\ImportedViewing;

/**
 * How watch history from another server joins what a profile has here (ADM-10). Nothing already
 * here is lowered: a watched title stays watched, and newer activity here wins over the import.
 * The import keeps the rules of a player's reports (ACT-01): a position before the recording
 * threshold is not kept, and one past the watched threshold makes the title watched. Applying the
 * result again changes nothing.
 */
final readonly class ImportMerge
{
    /** The title becomes watched. */
    public const WATCHED = 'watched';

    /** A position to resume from is stored. */
    public const RESUMED = 'resumed';

    /** What is here already says as much, or is newer. */
    public const KEPT = 'kept';

    /** Before the recording threshold: not kept, as a player's report would not be. */
    public const TOO_SHORT = 'too_short';

    public function __construct(private ProgressRules $rules = new ProgressRules())
    {
    }

    /**
     * @param Progress|null $current what the profile has of the title now
     * @param DateTimeImmutable $now  the time used when the other server gives none
     *
     * @return array{0: string, 1: Progress|null} the outcome, and the progress to store (null: store nothing)
     */
    public function merge(?Progress $current, ImportedViewing $viewing, DateTimeImmutable $now): array
    {
        $duration = $viewing->durationMs !== null && $viewing->durationMs > 0 ? $viewing->durationMs : null;
        $position = $duration === null ? $viewing->positionMs : min($viewing->positionMs, $duration);
        $at       = $viewing->lastPlayedAt ?? $now;
        $watched  = $viewing->watched || $this->rules->reachesWatched($position, $duration);

        if ($current?->state === WatchState::Watched) {
            return [self::KEPT, null];
        }

        if (! $watched && $position < $this->rules->recordAfterMs) {
            return [self::TOO_SHORT, null];
        }

        // Progress here that is as new as the import, or newer, stays; so does progress whose time the import cannot compare with.
        if ($current !== null && ($viewing->lastPlayedAt === null || $current->lastPlayedAt >= $viewing->lastPlayedAt)) {
            return [self::KEPT, null];
        }

        if ($watched) {
            return [self::WATCHED, new Progress(
                WatchState::Watched,
                0,
                $current->durationMs ?? $duration,
                max($current->playCount ?? 0, $viewing->playCount, 1),
                $at,
            )];
        }

        return [self::RESUMED, new Progress(WatchState::Partial, $position, $duration, $current->playCount ?? 0, $at)];
    }
}
