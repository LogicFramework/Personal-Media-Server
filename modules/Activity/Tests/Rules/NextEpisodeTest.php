<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use Modules\Activity\Services\Rules\NextEpisode;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class NextEpisodeTest extends RulesTestCase
{
    /** @return iterable<string, array{list<string>, string, ?string, 3?: array<string, list<int>>, 4?: ?int}> */
    public static function cases(): iterable
    {
        yield 'same season' => [['1x1', '1x2'], '1x1', '1x2'];
        yield 'input order is irrelevant' => [['2x1', '1x2', '1x10', '1x1'], '1x2', '1x10'];
        yield 'next season' => [['1x1', '1x2', '2x1'], '1x2', '2x1'];
        yield 'gap in episode numbers' => [['1x1', '1x4'], '1x1', '1x4'];
        yield 'gap in season numbers' => [['1x9', '4x3'], '1x9', '4x3'];
        yield 'last episode' => [['1x1', '1x2'], '1x2', null];
        yield 'specials do not follow the finale' => [['0x1', '1x1'], '1x1', null];
        yield 'specials do not lead into season one' => [['0x1', '1x1'], '0x1', null];
        yield 'special to special' => [['0x1', '0x3', '1x1'], '0x1', '0x3'];
        yield 'missing episode skipped' => [['1x1', '!1x2', '1x3'], '1x1', '1x3'];
        yield 'nothing playable left' => [['1x1', '!1x2'], '1x1', null];
        yield 'after a missing episode' => [['!1x1', '1x2'], '1x1', '1x2'];
        yield 'unknown title' => [['1x1', '1x2'], '9x9', null];

        $double = ['1x1' => [50], '1x2' => [50]];
        yield 'double episode file skips its second half' => [['1x1', '1x2', '1x3'], '1x1', '1x3', $double, 50];
        yield 'from the second half' => [['1x1', '1x2', '1x3'], '1x2', '1x3', $double, 50];
        yield 'file unknown skips nothing' => [['1x1', '1x2', '1x3'], '1x1', '1x2', $double, null];
        yield 'double file ends the show' => [['1x1', '1x2'], '1x1', null, $double, 50];
        yield 'double file across seasons' => [['1x9', '2x1', '2x2'], '1x9', '2x2', ['1x9' => [50], '2x1' => [50]], 50];
        yield 'double version played' => [['1x1', '1x2', '1x3'], '1x1', '1x3', ['1x1' => [50, 51], '1x2' => [50, 52]], 50];
        yield 'single version played' => [['1x1', '1x2', '1x3'], '1x1', '1x2', ['1x1' => [50, 51], '1x2' => [50, 52]], 51];
    }

    /**
     * @param list<string>             $codes
     * @param array<string, list<int>> $files
     */
    #[DataProvider('cases')]
    public function testNextEpisode(array $codes, string $current, ?string $expected, array $files = [], ?int $playedFile = null): void
    {
        $next = (new NextEpisode())->after(self::showOf($codes, $files), self::id($current), $playedFile);

        $this->assertSame($expected, self::code($next?->titleId));
    }

    /** @return iterable<string, array{list<string>, string, ?string, 3?: array<string, list<int>>, 4?: ?int}> */
    public static function previous(): iterable
    {
        yield 'same season' => [['1x1', '1x2'], '1x2', '1x1'];
        yield 'input order is irrelevant' => [['2x1', '1x2', '1x10', '1x1'], '1x10', '1x2'];
        yield 'previous season' => [['1x1', '1x2', '2x1'], '2x1', '1x2'];
        yield 'first episode' => [['1x1', '1x2'], '1x1', null];
        yield 'season one does not follow specials' => [['0x1', '1x1'], '1x1', null];
        yield 'special to special' => [['0x1', '0x3', '1x1'], '0x3', '0x1'];
        yield 'missing episode skipped' => [['1x1', '!1x2', '1x3'], '1x3', '1x1'];
        yield 'nothing playable before' => [['!1x1', '1x2'], '1x2', null];
        yield 'unknown title' => [['1x1', '1x2'], '9x9', null];
        yield 'double episode file skips its other half' => [['1x1', '1x2', '1x3'], '1x3', '1x1', ['1x2' => [50], '1x3' => [50]], 50];
        yield 'from the second half of a double file' => [['1x0', '1x1', '1x2'], '1x2', '1x0', ['1x1' => [50], '1x2' => [50]], 50];
    }

    /**
     * @param list<string>             $codes
     * @param array<string, list<int>> $files
     */
    #[DataProvider('previous')]
    public function testPreviousEpisode(array $codes, string $current, ?string $expected, array $files = [], ?int $playedFile = null): void
    {
        $before = (new NextEpisode())->before(self::showOf($codes, $files), self::id($current), $playedFile);

        $this->assertSame($expected, self::code($before?->titleId));
    }
}
