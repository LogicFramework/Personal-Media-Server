<?php

declare(strict_types=1);

namespace Modules\Library\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Library\Markers\SegmentMatcher;

/**
 * The stretch two fingerprints share is found wherever it lies in each, with small differences.
 *
 * @internal
 */
final class SegmentMatcherTest extends CIUnitTestCase
{
    /** @return list<int> */
    private function noise(int $count, int $seed): array
    {
        mt_srand($seed);

        return array_map(static fn (): int => mt_rand(0, 0xFFFFFFFF), range(1, $count));
    }

    public function testTheSharedSongIsFoundAtDifferentPlacesInEachEpisode(): void
    {
        $song = $this->noise(600, 1);
        // A recap of different lengths before the song, other scenes after it.
        $first  = [...$this->noise(200, 2), ...$song, ...$this->noise(900, 3)];
        $second = [...$this->noise(450, 4), ...$song, ...$this->noise(700, 5)];

        // One bit off here and there, as two encodings of the same sound give.
        foreach ([10, 200, 333] as $i) {
            $second[450 + $i] ^= 0b101;
        }

        $this->assertSame(['a' => 200, 'b' => 450, 'length' => 600], (new SegmentMatcher())->longest($first, $second, 120));
    }

    public function testNothingIsFoundWhenTheyShareTooLittle(): void
    {
        $song   = $this->noise(80, 6);
        $first  = [...$this->noise(300, 7), ...$song];
        $second = [...$song, ...$this->noise(300, 8)];

        $this->assertNull((new SegmentMatcher())->longest($first, $second, 120));
        $this->assertNull((new SegmentMatcher())->longest($this->noise(500, 9), $this->noise(500, 10), 120));
    }

    public function testAShortDifferenceInsideTheSongDoesNotSplitIt(): void
    {
        $song = $this->noise(400, 11);
        $other = $song;

        // A second of something else in the middle of one of them.
        foreach (range(150, 157) as $i) {
            $other[$i] = ~$other[$i] & 0xFFFFFFFF;
        }

        $found = (new SegmentMatcher())->longest([...$this->noise(50, 12), ...$song], [...$other, ...$this->noise(50, 13)], 120);
        $this->assertSame(400, $found['length'] ?? null);
    }
}
