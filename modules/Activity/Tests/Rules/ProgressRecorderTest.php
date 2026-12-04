<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use InvalidArgumentException;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\ProgressRecorder;
use Modules\Activity\Services\Rules\ProgressRules;
use Modules\Activity\Services\Rules\WatchState;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ProgressRecorderTest extends RulesTestCase
{
    private const HOUR = 3_600_000;

    /** @return iterable<string, array{int, ?int, bool, ?string, 4?: int}> */
    public static function firstReports(): iterable
    {
        yield 'start' => [0, self::HOUR, false, null];
        yield 'just under a minute' => [59_999, self::HOUR, false, null];
        yield 'one minute' => [60_000, self::HOUR, false, 'partial', 60_000];
        yield 'just under 90 %' => [3_239_999, self::HOUR, false, 'partial', 3_239_999];
        yield 'exactly 90 %' => [3_240_000, self::HOUR, false, 'watched', 3_240_000];
        yield 'past the duration is clamped' => [4_000_000, self::HOUR, false, 'watched', self::HOUR];
        yield 'ended before 90 % is not trusted' => [1_800_000, self::HOUR, true, 'partial', 1_800_000];
        yield 'short title finished under a minute' => [28_000, 30_000, false, 'watched', 28_000];
        yield 'short title, early' => [10_000, 30_000, false, null];
        yield 'unknown duration' => [5_000_000, null, false, 'partial', 5_000_000];
        yield 'unknown duration, early' => [10_000, null, false, null];
        yield 'unknown duration, ended' => [5_000_000, null, true, 'watched', 5_000_000];
        yield 'unknown duration, ended early' => [10_000, null, true, 'watched', 10_000];
        yield 'zero duration' => [120_000, 0, false, 'partial', 120_000];
        yield 'zero duration, at start' => [0, 0, false, null];
        yield 'zero duration, ended' => [120_000, 0, true, 'watched', 120_000];
        yield 'negative duration' => [120_000, -1, false, 'partial', 120_000];
    }

    #[DataProvider('firstReports')]
    public function testFirstReport(int $position, ?int $duration, bool $ended, ?string $state, int $stored = 0): void
    {
        $result = (new ProgressRecorder())->record(null, $position, $duration, self::at(1), $ended);

        if ($state === null) {
            $this->assertNull($result);

            return;
        }

        $this->assertNotNull($result);
        $this->assertSame($state, $result->state->value);
        $this->assertSame($stored, $result->positionMs);
        $this->assertSame($duration > 0 ? $duration : null, $result->durationMs);
        $this->assertSame($state === 'watched' ? 1 : 0, $result->playCount);
        $this->assertEquals(self::at(1), $result->lastPlayedAt);
    }

    /**
     * Reports applied in turn to a one hour title; ignored ones leave state and time alone.
     *
     * @return iterable<string, array{list<int>, string, int, int, int}>
     */
    public static function sequences(): iterable
    {
        yield 'credits do not count again' => [[3_300_000, 3_400_000, 3_600_000], 'watched', 3_600_000, 1, 3];
        yield 'brief reopening keeps watched' => [[3_300_000, 5_000], 'watched', 3_300_000, 1, 1];
        yield 'rewatch in progress' => [[3_300_000, 600_000], 'partial', 600_000, 1, 2];
        yield 'rewatch completed' => [[3_300_000, 600_000, 3_300_000], 'watched', 3_300_000, 2, 3];
        yield 'seek back past a minute' => [[1_800_000, 120_000], 'partial', 120_000, 0, 2];
        yield 'restart keeps the old position' => [[1_800_000, 20_000], 'partial', 1_800_000, 0, 1];
    }

    /** @param list<int> $positions */
    #[DataProvider('sequences')]
    public function testSequence(array $positions, string $state, int $position, int $plays, int $changedAt): void
    {
        $recorder = new ProgressRecorder();
        $progress = null;

        foreach ($positions as $i => $report) {
            $progress = $recorder->record($progress, $report, self::HOUR, self::at($i + 1));
        }

        $this->assertNotNull($progress);
        $this->assertSame($state, $progress->state->value);
        $this->assertSame($position, $progress->positionMs);
        $this->assertSame($plays, $progress->playCount);
        $this->assertEquals(self::at($changedAt), $progress->lastPlayedAt);
        $this->assertSame($state === 'watched' ? 0 : $position, $progress->resumePositionMs());
    }

    public function testThresholdsAreConfigurable(): void
    {
        $recorder = new ProgressRecorder(new ProgressRules(recordAfterMs: 10_000, watchedPercent: 50));

        $this->assertNull($recorder->record(null, 9_999, self::HOUR, self::at(1)));
        $this->assertSame(WatchState::Partial, $recorder->record(null, 10_000, self::HOUR, self::at(1))?->state);
        $this->assertSame(WatchState::Watched, $recorder->record(null, 1_800_000, self::HOUR, self::at(1))?->state);
    }

    /** @return iterable<string, array{int, int}> */
    public static function invalidRules(): iterable
    {
        yield 'negative threshold' => [-1, 90];
        yield 'zero percent' => [60_000, 0];
        yield 'over 100 percent' => [60_000, 101];
    }

    #[DataProvider('invalidRules')]
    public function testInvalidRulesAreRejected(int $recordAfter, int $percent): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProgressRules($recordAfter, $percent);
    }

    public function testNegativePositionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ProgressRecorder())->record(null, -1, self::HOUR, self::at(1));
    }

    public function testUnwatchedProgressCannotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Progress(WatchState::Unwatched, 0, null, 0, self::at(1));
    }
}
