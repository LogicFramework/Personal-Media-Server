<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use Modules\Activity\Services\Rules\ManualMarking;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\WatchState;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ManualMarkingTest extends RulesTestCase
{
    private const SHOW = ['0x1', '1x1', '1x2', '!1x3', '2x1'];
    private const PROGRESS = ['1x1' => 'w@1', '1x2' => 'p@2'];

    /**
     * Scope: an episode code, a season number, or null for the whole show.
     *
     * @return iterable<string, array{string|int|null, list<string>, list<string>}>
     */
    public static function scopes(): iterable
    {
        yield 'unwatched episode' => ['2x1', ['2x1'], []];
        yield 'partial episode' => ['1x2', ['1x2'], ['1x2']];
        yield 'watched episode' => ['1x1', [], ['1x1']];
        yield 'season, including missing episodes' => [1, ['1x2', '1x3'], ['1x1', '1x2']];
        yield 'specials season' => [0, ['0x1'], []];
        yield 'unknown season' => [8, [], []];
        yield 'whole show, including specials' => [null, ['0x1', '1x2', '1x3', '2x1'], ['1x1', '1x2']];
    }

    /**
     * @param list<string> $marked  codes whose progress changes when marked watched
     * @param list<string> $cleared codes whose progress is removed when cleared
     */
    #[DataProvider('scopes')]
    public function testCascade(string|int|null $scope, array $marked, array $cleared): void
    {
        $ids = is_string($scope) ? [self::id($scope)] : self::showOf(self::SHOW)->titleIds($scope);
        $progress = self::progressOf(self::PROGRESS);
        $marking = new ManualMarking();

        $changes = $marking->markWatched($ids, $progress, self::at(50));

        $this->assertSame($marked, array_map(self::code(...), array_keys($changes)));
        $this->assertSame($cleared, array_map(self::code(...), $marking->clearWatched($ids, $progress)));

        foreach ($changes as $change) {
            $this->assertSame(WatchState::Watched, $change->state);
            $this->assertSame(0, $change->positionMs);
            $this->assertEquals(self::at(50), $change->lastPlayedAt);
        }
    }

    /** @return iterable<string, array{?Progress, int, ?int}> */
    public static function movies(): iterable
    {
        yield 'never played' => [null, 0, null];
        yield 'partial' => [self::progress('p@1'), 0, 3_600_000];
        yield 'being rewatched' => [new Progress(WatchState::Partial, 90_000, null, 3, self::at(1)), 3, null];
    }

    #[DataProvider('movies')]
    public function testMarkingIsNotAPlay(?Progress $current, int $plays, ?int $duration): void
    {
        $progress = $current === null ? [] : [7 => $current];

        $change = (new ManualMarking())->markWatched([7], $progress, self::at(2))[7];

        $this->assertSame($plays, $change->playCount);
        $this->assertSame($duration, $change->durationMs);
        $this->assertSame(0, $change->resumePositionMs());
    }
}
