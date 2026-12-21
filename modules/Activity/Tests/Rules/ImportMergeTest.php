<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use DateTimeImmutable;
use Modules\Activity\Services\ImportedViewing;
use Modules\Activity\Services\Rules\ImportMerge;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\WatchState;
use PHPUnit\Framework\TestCase;

/**
 * Watch history from another server (ADM-10): the 60 s and 90 % rules hold, nothing here is
 * lowered, newer activity here wins, and applying the result again changes nothing.
 *
 * @internal
 */
final class ImportMergeTest extends TestCase
{
    private const MINUTES_90 = 5_400_000;

    private ImportMerge $merge;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->merge = new ImportMerge();
        $this->now   = new DateTimeImmutable('2026-12-21 12:00:00 UTC');
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time . ' UTC');
    }

    public function testAPlayedTitleBecomesWatchedAtTheOtherServersTime(): void
    {
        [$outcome, $after] = $this->merge->merge(null, new ImportedViewing(1, true, 0, self::MINUTES_90, self::at('2024-03-01 20:00:00'), 3), $this->now);

        $this->assertSame(ImportMerge::WATCHED, $outcome);
        $this->assertSame(WatchState::Watched, $after?->state);
        $this->assertSame(0, $after->positionMs);
        $this->assertSame(3, $after->playCount);
        $this->assertSame('2024-03-01 20:00:00', $after->lastPlayedAt->format('Y-m-d H:i:s'));
    }

    public function testWithoutATimeTheImportIsDatedNow(): void
    {
        [, $after] = $this->merge->merge(null, new ImportedViewing(1, true), $this->now);

        $this->assertEquals($this->now, $after?->lastPlayedAt);
        $this->assertSame(1, $after->playCount);
    }

    public function testAPositionPastNinetyPercentIsWatched(): void
    {
        [$outcome, $after] = $this->merge->merge(null, new ImportedViewing(1, false, 4_860_000, self::MINUTES_90, self::at('2024-03-01 20:00:00')), $this->now);

        $this->assertSame(ImportMerge::WATCHED, $outcome);
        $this->assertSame(WatchState::Watched, $after?->state);

        [$outcome] = $this->merge->merge(null, new ImportedViewing(1, false, 4_859_000, self::MINUTES_90, self::at('2024-03-01 20:00:00')), $this->now);
        $this->assertSame(ImportMerge::RESUMED, $outcome);
    }

    public function testAPositionUnderAMinuteIsNotKept(): void
    {
        [$outcome, $after] = $this->merge->merge(null, new ImportedViewing(1, false, 59_999, self::MINUTES_90, self::at('2024-03-01 20:00:00')), $this->now);

        $this->assertSame(ImportMerge::TOO_SHORT, $outcome);
        $this->assertNull($after);

        [$outcome, $after] = $this->merge->merge(null, new ImportedViewing(1, false, 60_000, self::MINUTES_90, self::at('2024-03-01 20:00:00')), $this->now);
        $this->assertSame(ImportMerge::RESUMED, $outcome);
        $this->assertSame(60_000, $after?->positionMs);
        $this->assertSame(WatchState::Partial, $after->state);
    }

    public function testAWatchedTitleIsNeverMadeUnwatchedOrMovedBack(): void
    {
        $watched = new Progress(WatchState::Watched, 0, self::MINUTES_90, 1, self::at('2020-01-01 10:00:00'));

        foreach ([new ImportedViewing(1, false, 1_200_000, self::MINUTES_90, self::at('2025-01-01 10:00:00')), new ImportedViewing(1, true, 0, null, self::at('2025-01-01 10:00:00'))] as $viewing) {
            $this->assertSame([ImportMerge::KEPT, null], $this->merge->merge($watched, $viewing, $this->now));
        }
    }

    public function testNewerProgressHereWinsAndOlderIsReplaced(): void
    {
        $here = new Progress(WatchState::Partial, 1_800_000, self::MINUTES_90, 0, self::at('2025-06-01 10:00:00'));

        $this->assertSame([ImportMerge::KEPT, null], $this->merge->merge($here, new ImportedViewing(1, false, 3_000_000, self::MINUTES_90, self::at('2025-05-01 10:00:00')), $this->now));
        $this->assertSame([ImportMerge::KEPT, null], $this->merge->merge($here, new ImportedViewing(1, true, 0, null, self::at('2025-05-01 10:00:00')), $this->now));
        // The other server cannot say when: what is here stays.
        $this->assertSame([ImportMerge::KEPT, null], $this->merge->merge($here, new ImportedViewing(1, false, 3_000_000, self::MINUTES_90), $this->now));

        [$outcome, $after] = $this->merge->merge($here, new ImportedViewing(1, false, 3_000_000, self::MINUTES_90, self::at('2025-07-01 10:00:00')), $this->now);
        $this->assertSame(ImportMerge::RESUMED, $outcome);
        $this->assertSame(3_000_000, $after?->positionMs);

        [$outcome, $after] = $this->merge->merge($here, new ImportedViewing(1, true, 0, null, self::at('2025-07-01 10:00:00'), 2), $this->now);
        $this->assertSame(ImportMerge::WATCHED, $outcome);
        $this->assertSame(self::MINUTES_90, $after?->durationMs);
        $this->assertSame(2, $after->playCount);
    }

    public function testApplyingTheResultAgainChangesNothing(): void
    {
        foreach ([new ImportedViewing(1, true, 0, null, self::at('2024-03-01 20:00:00')), new ImportedViewing(1, false, 600_000, self::MINUTES_90, self::at('2024-03-01 20:00:00')), new ImportedViewing(1, false, 600_000, self::MINUTES_90)] as $viewing) {
            [, $first] = $this->merge->merge(null, $viewing, $this->now);
            $this->assertNotNull($first);
            $this->assertSame([ImportMerge::KEPT, null], $this->merge->merge($first, $viewing, $this->now->modify('+1 day')));
        }
    }
}
