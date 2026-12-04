<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use DateTimeImmutable;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\ShowEpisodes;
use Modules\Activity\Services\Rules\WatchState;
use PHPUnit\Framework\TestCase;

/**
 * Compact notation for tables. Episode codes are "season x episode" ("1x2"; season 0
 * is specials) and the title id is season * 100 + episode. Progress is "w@5" (watched)
 * or "p@5" (partial, ten minutes in), where 5 is the minute of the last activity.
 *
 * @internal
 */
abstract class RulesTestCase extends TestCase
{
    protected const TEN_MINUTES = 600_000;

    protected static function at(int $minute): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-01-01T00:00:00Z'))->modify("+{$minute} minutes");
    }

    protected static function id(string $code): int
    {
        [$season, $episode] = array_map(intval(...), explode('x', $code));

        return $season * 100 + $episode;
    }

    protected static function code(?int $titleId): ?string
    {
        return $titleId === null ? null : intdiv($titleId, 100) . 'x' . ($titleId % 100);
    }

    /**
     * @param list<string>             $codes   a leading "!" marks a missing episode
     * @param array<string, list<int>> $files   file ids of episodes that do not just have their own file
     */
    protected static function showOf(array $codes, array $files = [], int $showId = 1): ShowEpisodes
    {
        $episodes = [];

        foreach ($codes as $code) {
            $missing = str_starts_with($code, '!');
            $code = ltrim($code, '!');
            [$season, $episode] = array_map(intval(...), explode('x', $code));
            $id = self::id($code);
            $episodes[] = new Episode($id, $season, $episode, $missing ? [] : ($files[$code] ?? [$id]));
        }

        return new ShowEpisodes($showId, $episodes);
    }

    protected static function progress(string $notation): Progress
    {
        [$state, $minute] = explode('@', $notation);
        $watched = $state === 'w';

        return new Progress(
            $watched ? WatchState::Watched : WatchState::Partial,
            self::TEN_MINUTES,
            3_600_000,
            $watched ? 1 : 0,
            self::at((int) $minute),
        );
    }

    /**
     * @param array<string, string> $table episode code => progress notation
     *
     * @return array<int, Progress>
     */
    protected static function progressOf(array $table): array
    {
        $progress = [];

        foreach ($table as $code => $notation) {
            $progress[self::id($code)] = self::progress($notation);
        }

        return $progress;
    }
}
