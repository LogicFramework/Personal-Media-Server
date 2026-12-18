<?php

declare(strict_types=1);

namespace Modules\Library\Markers;

/**
 * Finds the longest stretch of sound two audio fingerprints share, such as the opening song of two
 * episodes of one season. A fingerprint is Chromaprint's list of 32-bit values, one every
 * ITEM_SECONDS. Pure arithmetic: no file, no process, no database.
 */
final class SegmentMatcher
{
    /** Seconds one fingerprint value covers (Chromaprint at 11025 Hz, a third of a 4096-sample frame). */
    public const ITEM_SECONDS = 0.1238;

    /** Values at the same place match when at most this many of their 32 bits differ. */
    private const BITS = 6;

    /** Values that may differ inside a stretch without ending it (about 3.5 seconds). */
    private const GAP = 28;

    /** How many of the most promising alignments are compared value by value. */
    private const CANDIDATES = 8;

    /**
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return array{a: int, b: int, length: int}|null where the stretch starts in each and how many values
     *                                                 it lasts; null when none lasts `$minItems`
     */
    public function longest(array $a, array $b, int $minItems): ?array
    {
        if ($a === [] || $b === []) {
            return null;
        }

        // Equal values point at how far one fingerprint is shifted against the other.
        $positions = [];

        foreach ($a as $i => $value) {
            $positions[$value][] = $i;
        }

        $votes = [];

        foreach ($b as $j => $value) {
            foreach ($positions[$value] ?? [] as $i) {
                $votes[$i - $j] = ($votes[$i - $j] ?? 0) + 1;
            }
        }

        arsort($votes);
        $best = null;

        foreach (array_slice($votes, 0, self::CANDIDATES, true) as $shift => $count) {
            if ($count < 3) {
                break;
            }

            $run = $this->run($a, $b, (int) $shift);

            if ($run !== null && $run['length'] >= $minItems && ($best === null || $run['length'] > $best['length'])) {
                $best = $run;
            }
        }

        return $best;
    }

    /**
     * The longest run of matching values with `$a[$i]` beside `$b[$i - $shift]`.
     *
     * @param list<int> $a
     * @param list<int> $b
     *
     * @return array{a: int, b: int, length: int}|null
     */
    private function run(array $a, array $b, int $shift): ?array
    {
        $from  = max(0, $shift);
        $to    = min(count($a), count($b) + $shift);
        $best  = null;
        $start = null;
        $last  = null;

        for ($i = $from; $i < $to; $i++) {
            if (self::bits($a[$i] ^ $b[$i - $shift]) > self::BITS) {
                continue;
            }

            if ($start === null || $i - $last > self::GAP) {
                $start = $i;
            }

            $last = $i;

            if ($best === null || $last - $start + 1 > $best['length']) {
                $best = ['a' => $start, 'b' => $start - $shift, 'length' => $last - $start + 1];
            }
        }

        return $best;
    }

    /** Set bits of a 32-bit value. */
    private static function bits(int $x): int
    {
        $x &= 0xFFFFFFFF;
        $x -= ($x >> 1) & 0x55555555;
        $x  = ($x & 0x33333333) + (($x >> 2) & 0x33333333);
        $x  = ($x + ($x >> 4)) & 0x0F0F0F0F;

        return (($x * 0x01010101) & 0xFFFFFFFF) >> 24;
    }
}
