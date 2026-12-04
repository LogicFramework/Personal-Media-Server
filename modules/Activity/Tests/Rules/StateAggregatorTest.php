<?php

declare(strict_types=1);

namespace Modules\Activity\Tests\Rules;

use Modules\Activity\Services\Rules\StateAggregator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class StateAggregatorTest extends RulesTestCase
{
    private const SHOW = ['0x1', '1x1', '1x2', '2x1'];

    /**
     * Expected: state, total, watched, partial.
     *
     * @return iterable<string, array{list<string>, array<string, string>, ?int, array{string, int, int, int}}>
     */
    public static function cases(): iterable
    {
        yield 'nothing played' => [self::SHOW, [], null, ['unwatched', 3, 0, 0]];
        yield 'one partial' => [self::SHOW, ['1x1' => 'p@1'], null, ['partial', 3, 0, 1]];
        yield 'one of several watched' => [self::SHOW, ['1x1' => 'w@1'], null, ['partial', 3, 1, 0]];
        yield 'all regular watched, special not' => [self::SHOW, ['1x1' => 'w@1', '1x2' => 'w@2', '2x1' => 'w@3'], null, ['watched', 3, 3, 0]];
        yield 'only a special watched' => [self::SHOW, ['0x1' => 'w@1'], null, ['unwatched', 3, 0, 0]];
        yield 'rewatching one episode' => [self::SHOW, ['1x1' => 'p@4', '1x2' => 'w@2', '2x1' => 'w@3'], null, ['partial', 3, 2, 1]];
        yield 'watched season' => [self::SHOW, ['1x1' => 'w@1', '1x2' => 'w@2'], 1, ['watched', 2, 2, 0]];
        yield 'untouched season' => [self::SHOW, ['1x1' => 'w@1'], 2, ['unwatched', 1, 0, 0]];
        yield 'specials season' => [self::SHOW, ['0x1' => 'w@1'], 0, ['watched', 1, 1, 0]];
        yield 'show of specials only' => [['0x1', '0x2'], ['0x1' => 'w@1'], null, ['partial', 2, 1, 0]];
        yield 'empty season' => [self::SHOW, [], 7, ['unwatched', 0, 0, 0]];
        yield 'empty show' => [[], [], null, ['unwatched', 0, 0, 0]];
        yield 'missing episodes still count' => [['1x1', '!1x2'], ['1x1' => 'w@1'], null, ['partial', 2, 1, 0]];
    }

    /**
     * @param list<string>                   $codes
     * @param array<string, string>          $progress
     * @param array{string, int, int, int}   $expected
     */
    #[DataProvider('cases')]
    public function testAggregation(array $codes, array $progress, ?int $season, array $expected): void
    {
        $aggregator = new StateAggregator();
        $show = self::showOf($codes);

        $result = $season === null
            ? $aggregator->show($show, self::progressOf($progress))
            : $aggregator->season($show, $season, self::progressOf($progress));

        $this->assertSame($expected, [$result->state->value, $result->total, $result->watched, $result->partial]);
        $this->assertSame($expected[1] - $expected[2], $result->remaining());
    }
}
