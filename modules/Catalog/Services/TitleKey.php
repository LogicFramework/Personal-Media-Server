<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use RuntimeException;
use Transliterator;

/**
 * A name reduced to what tells titles apart: lower case, without accents or
 * punctuation. "Amélie", "amelie" and "AMELIE." are the same title.
 */
final class TitleKey
{
    private static ?Transliterator $unaccent = null;

    public static function of(string $name): string
    {
        // Only the combining accents of European scripts: the marks of other
        // scripts can change the word.
        self::$unaccent ??= Transliterator::create('NFD; [\u0300-\u036F] Remove; NFC; Lower')
            ?? throw new RuntimeException('The intl extension cannot remove accents.');

        $plain = (string) self::$unaccent->transliterate($name);
        $plain = (string) preg_replace('/[\'’]/u', '', $plain);
        $plain = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $plain));

        // A name made of symbols only is still a name.
        return $plain !== '' ? $plain : mb_strtolower(trim($name));
    }
}
