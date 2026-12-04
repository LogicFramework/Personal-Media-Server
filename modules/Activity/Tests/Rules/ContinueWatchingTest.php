<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use Modules\Activity\Services\Rules\ContinueEntry;
use Modules\Activity\Services\Rules\ContinueWatching;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class ContinueWatchingTest extends RulesTestCase
{
    private const SHOW = ['0x1', '0x2', '1x1', '1x2', '1x3', '2x1'];

    /** @return iterable<string, array{array<string, string>, ?string, 2?: list<string>}> */
    public static function shows(): iterable
    {
        yield 'never played' => [[], null];
        yield 'resume partial' => [['1x1' => 'p@1'], 'resume 1x1'];
        yield 'next after watched' => [['1x1' => 'w@1'], 'next 1x2'];
        yield 'next season' => [['1x3' => 'w@1'], 'next 2x1'];
        yield 'finished show' => [['1x1' => 'w@1', '1x2' => 'w@2', '1x3' => 'w@3', '2x1' => 'w@4'], null];
        yield 'latest watched decides, not the furthest' => [['2x1' => 'w@1', '1x1' => 'w@2'], 'next 1x2'];
        yield 'already watched episodes are passed over' => [['1x2' => 'w@1', '1x1' => 'w@2'], 'next 1x3'];
        yield 'following partial is resumed' => [['1x2' => 'p@1', '1x1' => 'w@2'], 'resume 1x2'];
        yield 'newest partial wins over older watched' => [['1x1' => 'w@1', '1x3' => 'p@2'], 'resume 1x3'];
        yield 'earlier partial left behind after the finale' => [['1x2' => 'p@1', '2x1' => 'w@2'], 'resume 1x2'];
        yield 'most recent of the partials left behind' => [['1x1' => 'p@2', '1x2' => 'p@1', '2x1' => 'w@3'], 'resume 1x1'];
        yield 'rewatching an episode of a finished show' => [['1x1' => 'p@9', '1x2' => 'w@2', '1x3' => 'w@3', '2x1' => 'w@4'], 'resume 1x1'];
        yield 'gap before the latest is not revisited' => [['1x1' => 'w@1', '1x3' => 'w@2'], 'next 2x1'];
        yield 'special in between does not move the show' => [['1x1' => 'w@1', '0x1' => 'w@2'], 'next 1x2'];
        yield 'partial special is resumed' => [['1x1' => 'w@1', '0x1' => 'p@2'], 'resume 0x1'];
        yield 'only specials watched' => [['0x1' => 'w@1'], 'next 0x2'];
        yield 'all specials watched' => [['0x1' => 'w@1', '0x2' => 'w@2'], null];
        yield 'season marked at once continues after it' => [['1x1' => 'w@5', '1x2' => 'w@5', '1x3' => 'w@5'], 'next 2x1'];
        yield 'show marked at once' => [['0x1' => 'w@5', '0x2' => 'w@5', '1x1' => 'w@5', '1x2' => 'w@5', '1x3' => 'w@5', '2x1' => 'w@5'], null];
        yield 'double episode in progress resumes the first' => [['1x2' => 'p@3', '1x1' => 'p@3'], 'resume 1x1'];
        yield 'double episode finished' => [['1x2' => 'w@3', '1x1' => 'w@3'], 'next 1x3'];
        yield 'missing next episode skipped' => [['1x1' => 'w@1'], 'next 1x3', ['1x1', '!1x2', '1x3']];
        yield 'nothing playable follows' => [['1x1' => 'w@1'], null, ['1x1', '!1x2']];
        yield 'missing partial falls back to the anchor' => [['1x1' => 'w@1', '1x2' => 'p@2'], 'next 1x3', ['1x1', '!1x2', '1x3']];
        yield 'anchor file gone, watch data still counts' => [['1x1' => 'w@1'], 'next 1x2', ['!1x1', '1x2']];
    }

    /**
     * @param array<string, string> $progress
     * @param list<string>          $codes
     */
    #[DataProvider('shows')]
    public function testShowEntry(array $progress, ?string $expected, array $codes = self::SHOW): void
    {
        $entries = (new ContinueWatching())->build([], [self::showOf($codes)], self::progressOf($progress));

        $this->assertSame(
            $expected === null ? [] : [$expected],
            array_map(static fn (ContinueEntry $e): string => $e->kind->value . ' ' . self::code($e->titleId), $entries),
        );

        if ($entries !== []) {
            $this->assertSame($entries[0]->kind->value === 'resume' ? self::TEN_MINUTES : 0, $entries[0]->positionMs);
            $this->assertSame(1, $entries[0]->showId);
        }
    }

    public function testMoviesAndShowsAreOrderedByLatestActivity(): void
    {
        $progress = self::progressOf(['1x1' => 'w@4', '2x1' => 'p@7']) + [
            9001 => self::progress('p@5'),
            9002 => self::progress('w@8'),
            9003 => self::progress('p@2'),
            9004 => self::progress('p@5'),
            9005 => self::progress('p@9'),
        ];

        $entries = (new ContinueWatching())->build(
            // 9005 has no present file and 9006 was never played.
            [9004, 9003, 9002, 9001, 9006],
            [self::showOf(['1x1', '1x2'], showId: 10), self::showOf(['2x1'], showId: 20), self::showOf(['3x1'], showId: 30)],
            $progress,
        );

        $this->assertSame(
            [[201, 20], [9001, null], [9004, null], [102, 10], [9003, null]],
            array_map(static fn (ContinueEntry $e): array => [$e->titleId, $e->showId], $entries),
        );
        $this->assertEquals(self::at(4), $entries[3]->lastActivityAt);
    }
}
