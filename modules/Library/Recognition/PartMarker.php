<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * Tells a file that is one piece of a title ("Movie (2001) cd1") from a title that
 * contains the word ("Movie Part 2 (2001)"). GuessIt reports both as a part.
 */
final class PartMarker
{
    private const DISC = '/(?<![\p{L}\p{N}])(?:cd|disc|disk)[ ._-]?([1-9]\d?)(?![\p{L}\p{N}])/iu';
    private const PART = '/(?<![\p{L}\p{N}])(part|pt)[ ._-]?([1-9]\d?|[ivx]+|one|two|three|four|five|six)(?![\p{L}\p{N}])/iu';

    /**
     * The number of this piece, or null when the file name does not mark one.
     */
    public static function number(string $stem, ?int $year, ParsedKind $kind): ?int
    {
        if (preg_match(self::DISC, $stem, $match) === 1) {
            return (int) $match[1];
        }

        // "Part 2" of an episode is part of the episode's name.
        if ($kind !== ParsedKind::Movie || preg_match(self::PART, $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        [$word, $number, $offset] = [strtolower($match[1][0]), $match[2][0], $match[0][1]];

        if (! ctype_digit($number)) {
            return null;
        }

        $yearAt = self::yearOffset($stem, $year);

        if ($yearAt !== null) {
            return $offset > $yearAt ? (int) $number : null;
        }

        return $word === 'pt' || str_ends_with(substr($stem, 0, $offset), ' - ') ? (int) $number : null;
    }

    /**
     * The words "Part 2" or "Part Two" as they appear in the name, if they belong to the title.
     */
    public static function titleWords(string $stem, ?int $year): ?string
    {
        if (self::number($stem, $year, ParsedKind::Movie) !== null) {
            return null;
        }

        if (preg_match(self::PART, $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $yearAt = self::yearOffset($stem, $year);

        if ($yearAt !== null && $match[0][1] > $yearAt) {
            return null;
        }

        return $match[1][0] . ' ' . $match[2][0];
    }

    private static function yearOffset(string $stem, ?int $year): ?int
    {
        if ($year === null) {
            return null;
        }

        $offset = strrpos($stem, (string) $year);

        return $offset === false ? null : $offset;
    }
}
