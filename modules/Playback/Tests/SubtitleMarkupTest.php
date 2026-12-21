<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Playback\Services\Captions\SubtitleMarkup;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ASS drawing commands are removed before conversion, also from hostile files.
 *
 * @internal
 */
final class SubtitleMarkupTest extends CIUnitTestCase
{
    private const LINE = 'Dialogue: 0,0:00:00.00,0:00:01.00,Default,,0,0,0,,';

    #[DataProvider('provideDrawingsAreRemoved')]
    public function testDrawingsAreRemoved(string $text, string $expected): void
    {
        $this->assertSame(self::LINE . $expected, SubtitleMarkup::prepareAss(self::LINE . $text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideDrawingsAreRemoved(): iterable
    {
        yield 'to the end of the line' => ['Hi {\\p1}m 0 0 l 1 1', 'Hi '];
        yield 'until switched off' => ['{\\an7\\p1}m 0 0{\\c&H00&}l 1 1{\\p0}Text', '{\\p0}Text'];
        yield 'twice' => ['{\\p1}a{\\p0}b{\\p2}c{\\p0}d', '{\\p0}b{\\p0}d'];
        yield 'off and on in one block' => ['{\\p1}a{\\p0\\p1}b{\\p0}c', '{\\p0}c'];
        yield 'position is no drawing' => ['{\\pos(1,2)}Text', '{\\pos(1,2)}Text'];
        yield 'unclosed block' => ['{\\p1 Text', '{\\p1 Text'];
        yield 'hard space' => ['a\\hb', "a\u{00A0}b"];
    }

    #[DataProvider('provideAHostileLineTakesNoQuadraticTime')]
    public function testAHostileLineTakesNoQuadraticTime(string $text): void
    {
        $start = microtime(true);
        $prepared = SubtitleMarkup::prepareAss(self::LINE . $text);

        $this->assertStringStartsWith('Dialogue:', $prepared);
        $this->assertLessThan(2.0, microtime(true) - $start);
    }

    /** @return iterable<string, array{string}> */
    public static function provideAHostileLineTakesNoQuadraticTime(): iterable
    {
        yield 'many p1 in an unclosed block' => ['{' . str_repeat('\\p1', 200_000) . '{}'];
        yield 'many p0 in an unclosed block' => ['{\\p1}{' . str_repeat('\\p0', 200_000)];
        yield 'many open blocks' => ['{\\p1}' . str_repeat('{\\p0', 200_000)];
        yield 'many drawings' => [str_repeat('{\\p1}x', 200_000)];
    }
}
