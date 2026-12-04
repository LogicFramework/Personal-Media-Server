<?php

declare(strict_types=1);

namespace Modules\Library\Support;

/**
 * Maps ISO 639 codes and common language names to ISO 639-1.
 */
final class Languages
{
    /** ISO 639-1 => other spellings: ISO 639-2 codes, common tags and names. */
    private const ALIASES = [
        'af' => ['afr', 'afrikaans'],
        'am' => ['amh', 'amharic'],
        'ar' => ['ara', 'arabic', 'العربية', 'عربي'],
        'az' => ['aze', 'azerbaijani'],
        'be' => ['bel', 'belarusian'],
        'bg' => ['bul', 'bulgarian'],
        'bn' => ['ben', 'bengali'],
        'bs' => ['bos', 'bosnian'],
        'ca' => ['cat', 'catalan'],
        'cs' => ['cze', 'ces', 'czech'],
        'cy' => ['wel', 'cym', 'welsh'],
        'da' => ['dan', 'danish', 'dansk'],
        'de' => ['ger', 'deu', 'german', 'deutsch'],
        'el' => ['gre', 'ell', 'greek'],
        'en' => ['eng', 'english'],
        'es' => ['spa', 'spanish', 'español', 'espanol', 'castellano', 'latino'],
        'et' => ['est', 'estonian'],
        'eu' => ['baq', 'eus', 'basque'],
        'fa' => ['per', 'fas', 'persian', 'farsi'],
        'fi' => ['fin', 'finnish', 'suomi'],
        'fil' => ['filipino'],
        'fr' => ['fre', 'fra', 'french', 'français', 'francais'],
        'ga' => ['gle', 'irish'],
        'gl' => ['glg', 'galician'],
        'gu' => ['guj', 'gujarati'],
        'he' => ['heb', 'hebrew', 'iw'],
        'hi' => ['hin', 'hindi'],
        'hr' => ['hrv', 'scr', 'croatian'],
        'hu' => ['hun', 'hungarian', 'magyar'],
        'hy' => ['arm', 'hye', 'armenian'],
        'id' => ['ind', 'indonesian'],
        'is' => ['ice', 'isl', 'icelandic'],
        'it' => ['ita', 'italian', 'italiano'],
        'ja' => ['jpn', 'japanese', 'jp'],
        'ka' => ['geo', 'kat', 'georgian'],
        'kk' => ['kaz', 'kazakh'],
        'km' => ['khm', 'khmer'],
        'kn' => ['kan', 'kannada'],
        'ko' => ['kor', 'korean'],
        'ku' => ['kur', 'kurdish'],
        'lt' => ['lit', 'lithuanian'],
        'lv' => ['lav', 'latvian'],
        'mk' => ['mac', 'mkd', 'macedonian'],
        'ml' => ['mal', 'malayalam'],
        'mn' => ['mon', 'mongolian'],
        'mr' => ['mar', 'marathi'],
        'ms' => ['may', 'msa', 'malay'],
        'my' => ['bur', 'mya', 'burmese'],
        'nb' => ['nob', 'bokmal', 'bokmål'],
        'ne' => ['nep', 'nepali'],
        'nl' => ['dut', 'nld', 'dutch', 'nederlands', 'flemish'],
        'no' => ['nor', 'norwegian', 'norsk'],
        'pa' => ['pan', 'punjabi'],
        'pl' => ['pol', 'polish', 'polski'],
        'pt' => ['por', 'pob', 'portuguese', 'português', 'portugues', 'brazilian'],
        'ro' => ['rum', 'ron', 'romanian'],
        'ru' => ['rus', 'russian'],
        'si' => ['sin', 'sinhala'],
        'sk' => ['slo', 'slk', 'slovak'],
        'sl' => ['slv', 'slovenian'],
        'so' => ['som', 'somali'],
        'sq' => ['alb', 'sqi', 'albanian'],
        'sr' => ['srp', 'scc', 'serbian'],
        'sv' => ['swe', 'swedish', 'svenska'],
        'sw' => ['swa', 'swahili'],
        'ta' => ['tam', 'tamil'],
        'te' => ['tel', 'telugu'],
        'th' => ['tha', 'thai'],
        'tl' => ['tgl', 'tagalog'],
        'tr' => ['tur', 'turkish', 'türkçe', 'turkce'],
        'uk' => ['ukr', 'ukrainian'],
        'ur' => ['urd', 'urdu'],
        'uz' => ['uzb', 'uzbek'],
        'vi' => ['vie', 'vietnamese'],
        'zh' => ['chi', 'zho', 'chinese', 'chs', 'cht', 'mandarin', 'cantonese'],
    ];

    /** @var array<string, string>|null */
    private static ?array $lookup = null;

    /**
     * Returns the ISO 639-1 code (ISO 639-3 for Filipino, which has none),
     * or null when the value is not a known language.
     */
    public static function normalize(string $value): ?string
    {
        if (self::$lookup === null) {
            self::$lookup = [];

            foreach (self::ALIASES as $code => $aliases) {
                self::$lookup[$code] = $code;

                foreach ($aliases as $alias) {
                    self::$lookup[$alias] = $code;
                }
            }
        }

        return self::$lookup[mb_strtolower(trim($value))] ?? null;
    }
}
