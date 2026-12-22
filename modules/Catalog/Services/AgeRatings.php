<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Content ratings as minimum ages (PRO-05). A label means something only in its country: "PG" is
 * 10 in the United States and 8 in the United Kingdom, so a label is read with the table of the
 * country it came from. Labels are those TMDB lists for films and television.
 */
final class AgeRatings
{
    /** The maximum ages an administrator can choose for a member. */
    public const LIMITS = [0, 6, 7, 10, 12, 13, 14, 15, 16, 18];

    /** Countries with a table, in the order a label of unknown origin is tried. */
    public const COUNTRIES = ['US', 'GB', 'DE', 'FR', 'RO'];

    /** Longest label kept; TMDB's longest is "IM-18-XXX". */
    public const MAX_LABEL = 20;

    /**
     * Minimum age by label. "Not rated" labels are absent: such a title is unrated.
     *
     * - US: MPA for films, TV Parental Guidelines for television. R and TV-MA admit no one under 17.
     * - GB: BBFC; television uses the same labels.
     * - DE: FSK; "FSK 12" and "12" are one label.
     * - FR: CNC for films, the CSA's -10 to -18 for television; TP and U are for everyone.
     * - RO: CNC for films (AG, AP-12, N-15, IM-18, IM-18-XXX; IC is older), CNA for television
     *   (AG, AP, 12, 15, 18). AP, parental agreement, is read as 12. The television labels and IC
     *   are not checked against TMDB's own list (validate).
     */
    private const TABLES = [
        'US' => [
            'G' => 0, 'PG' => 10, 'PG-13' => 13, 'R' => 17, 'NC-17' => 18,
            'TV-Y' => 0, 'TV-Y7' => 7, 'TV-Y7-FV' => 7, 'TV-G' => 0, 'TV-PG' => 10, 'TV-14' => 14, 'TV-MA' => 17,
        ],
        'GB' => ['U' => 0, 'UC' => 0, 'PG' => 8, '12A' => 12, '12' => 12, '15' => 15, '18' => 18, 'R18' => 18],
        'DE' => ['0' => 0, '6' => 6, '12' => 12, '16' => 16, '18' => 18],
        'FR' => ['U' => 0, 'TP' => 0, '10' => 10, '12' => 12, '16' => 16, '18' => 18],
        'RO' => [
            'AG' => 0, 'AP-12' => 12, 'N-15' => 15, 'IM-18' => 18, 'IM-18-XXX' => 18, 'IC' => 18,
            'AP' => 12, '12' => 12, '15' => 15, '18' => 18,
        ],
    ];

    /**
     * The minimum age of a label of a country. A label that is only a number (as most European
     * systems use) is that age in any country; anything else unknown is unrated.
     */
    public static function age(?string $label, ?string $country): ?int
    {
        $key = self::key($label);

        if ($key === '') {
            return null;
        }

        $age = self::TABLES[strtoupper((string) $country)][$key] ?? null;

        if ($age === null && preg_match('/\A\d{1,2}\z/', $key) === 1 && (int) $key <= 21) {
            $age = min(18, (int) $key);
        }

        return $age;
    }

    /**
     * The minimum age of a label whose country is not known, as for labels stored before countries
     * were: the first country whose table has it.
     */
    public static function guess(?string $label): ?int
    {
        foreach (self::COUNTRIES as $country) {
            $age = self::age($label, $country);

            if ($age !== null) {
                return $age;
            }
        }

        return null;
    }

    /**
     * The rating written in an NFO file (REC-08): "PG-13", "Rated R for violence", a country before
     * the label ("US:PG-13", "DE-16") or several of them separated by "/". The first whose age is
     * known is taken, otherwise the first; a label without a country is read as guess() does.
     *
     * @return array{label: string, age: int|null}|null
     */
    public static function written(?string $text): ?array
    {
        $first = null;

        foreach (explode('/', (string) preg_replace('~\bN/A\b~i', '', (string) $text)) as $part) {
            $country = null;
            $label   = trim($part);

            // "PG-13" and "AP-12" are labels: only a country with a table goes before a hyphen.
            if (preg_match('/\A(?:([a-z]{2})\s*:|(' . implode('|', self::COUNTRIES) . ')-)\s*(.*)\z/isu', $label, $found) === 1) {
                $country = strtoupper($found[1] . $found[2]);
                $label   = $found[3];
            }

            $label = self::label((string) preg_replace(['/\Arated\s+(?=\S)/iu', '/\s+for\s.*\z/isu'], '', $label));

            if ($label === null) {
                continue;
            }

            $rating = ['label' => $label, 'age' => $country === null ? self::guess($label) : self::age($label, $country)];

            if ($rating['age'] !== null) {
                return $rating;
            }

            $first ??= $rating;
        }

        return $first;
    }

    /** A label as it is stored and shown: trimmed and short; null for none. */
    public static function label(?string $label): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', (string) $label));

        return $label === '' ? null : mb_substr($label, 0, self::MAX_LABEL);
    }

    /** The label reduced to how the tables write it: "FSK 12" → "12", "-16" → "16", "18+" → "18". */
    private static function key(?string $label): string
    {
        $key = strtoupper((string) preg_replace('/\s+/', '', (string) $label));
        $key = (string) preg_replace('/\AFSK-?/', '', $key);

        return (string) preg_replace('/\A-(?=\d)|(?<=\d)\+\z/', '', $key);
    }
}
