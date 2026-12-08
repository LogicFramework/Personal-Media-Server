<?php

declare(strict_types=1);

namespace App\Database\Sqlite;

/**
 * pg_trgm's word_similarity() in PHP (ADR-18): how well the first text matches a continuous
 * stretch of the second one, from 0 to 1. Both texts are expected folded (pms_fold).
 *
 * A text is cut into words; each word is padded with two spaces before and one after and
 * split into trigrams. The score is the best ratio common / (needle + stretch - common) over
 * all stretches of the second text's ordered trigrams.
 */
final class WordSimilarity
{
    /** @var array<string, array<string, int>> the trigrams of the last needles, by text */
    private static array $needles = [];

    /**
     * Whether the similarity reaches the threshold: 1 or 0. Most rows are rejected after one
     * pass over their trigrams, which is what keeps a search over thousands of names fast.
     */
    public static function reaches(?string $needle, ?string $haystack, float $threshold): int
    {
        return self::score($needle, $haystack, $threshold) >= $threshold ? 1 : 0;
    }

    public static function of(?string $needle, ?string $haystack): float
    {
        return self::score($needle, $haystack, 0.0);
    }

    private static function score(?string $needle, ?string $haystack, float $threshold): float
    {
        if ($needle === null || $haystack === null) {
            return 0.0;
        }

        if (! isset(self::$needles[$needle])) {
            // A search compares one needle with many rows; a few are enough to remember.
            self::$needles = array_slice(self::$needles, -7);
            self::$needles[$needle] = array_flip(self::trigrams($needle));
        }

        $wanted = self::$needles[$needle];
        $text   = self::trigrams($haystack);

        if ($wanted === [] || $text === []) {
            return 0.0;
        }

        $size = count($wanted);

        // No stretch can score more than the share of the needle's trigrams found at all.
        $found = 0;

        foreach ($wanted as $gram => $unused) {
            if (in_array($gram, $text, true)) {
                $found++;
            }
        }

        if ($found / $size < $threshold) {
            return 0.0;
        }

        $best = 0.0;

        foreach (array_keys($text) as $start) {
            $seen   = [];
            $common = 0;
            $width  = 0;

            for ($i = $start, $n = count($text); $i < $n; $i++) {
                $gram = $text[$i];

                if (! isset($seen[$gram])) {
                    $seen[$gram] = true;
                    $width++;

                    if (isset($wanted[$gram])) {
                        $common++;
                    }
                }

                if ($common === 0) {
                    continue;
                }

                $best = max($best, $common / ($size + $width - $common));

                if ($common === $size && $width === $size) {
                    return 1.0;
                }
            }
        }

        return $best;
    }

    /**
     * @return list<string> in order, unique within a word
     */
    private static function trigrams(string $text): array
    {
        $grams = [];

        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $padded = '  ' . $word . ' ';
            $length = mb_strlen($padded, 'UTF-8');
            $inWord = [];

            for ($i = 0; $i + 3 <= $length; $i++) {
                $gram = mb_substr($padded, $i, 3, 'UTF-8');

                if (! isset($inWord[$gram])) {
                    $inWord[$gram] = true;
                    $grams[]       = $gram;
                }
            }
        }

        return $grams;
    }
}
