<?php

declare(strict_types=1);

namespace App\Database\Sqlite;

use Normalizer;

/**
 * Lower-cases a name and removes its accents, the way the search compares names (it replaces
 * PostgreSQL's pms_fold: unaccent(lower(value))). Letters that do not decompose into a base
 * letter and a mark are mapped by hand, as the unaccent rules of PostgreSQL do.
 */
final class Folding
{
    private const SPECIAL = [
        'ı' => 'i', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd', 'ð' => 'd', 'ß' => 'ss',
        'æ' => 'ae', 'œ' => 'oe', 'þ' => 'th', 'ħ' => 'h', 'ŧ' => 't',
    ];

    public static function fold(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // The dotted capital I of Turkish lower-cases to "i" plus a combining dot, which is removed below.
        $lower      = mb_strtolower($value, 'UTF-8');
        $decomposed = class_exists(Normalizer::class) ? Normalizer::normalize($lower, Normalizer::FORM_D) : $lower;
        $plain      = preg_replace('/\p{Mn}+/u', '', $decomposed === false ? $lower : $decomposed) ?? $lower;

        return strtr($plain, self::SPECIAL);
    }
}
