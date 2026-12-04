<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

use Modules\Library\Support\Languages;

/**
 * What the part of a subtitle file name after the video's name says,
 * for example "en.forced", "pt-BR" or "3_English (SDH)".
 */
final readonly class SubtitleNameTags
{
    private const FORCED = ['forced', 'foreign'];
    private const SDH    = ['sdh', 'cc'];

    /** Words that say nothing but are normal in a subtitle name. */
    private const FILLER = ['default', 'full', 'sub', 'subs', 'subtitle', 'subtitles', 'simplified', 'traditional'];

    private function __construct(
        public ?string $language,
        public bool $isForced,
        public bool $isSdh,
        /** The last word is understood and at least one gives a language or flag. */
        public bool $endsInTags,
        /** Every word is understood and at least one gives a language or flag. */
        public bool $onlyTags,
    ) {
    }

    public static function parse(string $suffix): self
    {
        $suffix = (string) preg_replace('/hearing[^\p{L}]*impaired/iu', ' sdh ', $suffix);

        // Region and script subtags ("pt-BR", "zh_Hans") must not be read as languages of their own.
        $suffix = (string) preg_replace_callback(
            '/(?<![\p{L}])(\p{L}{2,3})[-_](?!HI|CC)([A-Z]{2}|Hans|Hant|419)(?![\p{L}\p{N}])/u',
            static fn (array $m): string => Languages::normalize($m[1]) === null ? $m[0] : $m[1],
            $suffix,
        );

        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($suffix), flags: PREG_SPLIT_NO_EMPTY) ?: [];

        $language = null;
        $forced   = $sdh = $hi = $unknown = $lastKnown = false;

        foreach ($words as $word) {
            $lastKnown = true;

            if (in_array($word, self::FORCED, true)) {
                $forced = true;
            } elseif (in_array($word, self::SDH, true)) {
                $sdh = true;
            } elseif ($word === 'hi') {
                $hi = true;
            } elseif (($code = Languages::normalize($word)) !== null) {
                $language = $code;
            } elseif (! in_array($word, self::FILLER, true) && ! ctype_digit($word)) {
                $unknown   = true;
                $lastKnown = false;
            }
        }

        // "hi" is Hindi on its own, and "hearing impaired" next to another language.
        if ($hi) {
            if ($language === null) {
                $language = 'hi';
            } else {
                $sdh = true;
            }
        }

        $informative = $language !== null || $forced || $sdh;

        return new self($language, $forced, $sdh, $informative && $lastKnown, $informative && ! $unknown);
    }
}
