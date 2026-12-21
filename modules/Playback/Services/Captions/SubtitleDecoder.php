<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

/**
 * Turns the bytes of a text subtitle into UTF-8.
 *
 * Order: an explicit encoding, a byte order mark, valid UTF-8, UTF-16 without a
 * mark, then the usual Windows code page of the language. A legacy code page
 * cannot be recognized from the bytes alone, so without a language only text
 * that looks Western European is accepted. Guessing wrong would show garbage.
 */
final class SubtitleDecoder
{
    /** Code page => ISO 639-1, 639-2 and region codes that usually use it. */
    private const CODE_PAGES = [
        'CP874'   => 'th tha',
        'CP932'   => 'ja jpn',
        'CP949'   => 'ko kor',
        'CP950'   => 'zht zh-tw zh-hk zh-hant',
        'GB18030' => 'zh zho chi zhs zh-cn zh-sg zh-hans',
        'CP1250'  => 'pl pol cs ces cze sk slk slo hu hun ro ron rum hr hrv sl slv bs bos sq sqi alb',
        'CP1251'  => 'ru rus uk ukr bg bul sr srp mk mkd mac be bel',
        'CP1252'  => 'en eng fr fra fre de deu ger es spa it ita pt por pt-br pt-pt pob nl nld dut sv swe da dan no nor nb nob fi fin is isl ice ca cat id ind ms msa may',
        'CP1253'  => 'el ell gre',
        'CP1254'  => 'tr tur az aze',
        'CP1255'  => 'he heb iw',
        'CP1256'  => 'ar ara fa fas per ur urd',
        'CP1257'  => 'lt lit lv lav et est',
        'CP1258'  => 'vi vie',
    ];

    /** Longest marks first: the UTF-32LE mark starts with the UTF-16LE one. */
    private const MARKS = [
        "\x00\x00\xFE\xFF" => 'UTF-32BE',
        "\xFF\xFE\x00\x00" => 'UTF-32LE',
        "\xEF\xBB\xBF"     => 'UTF-8',
        "\xFE\xFF"         => 'UTF-16BE',
        "\xFF\xFE"         => 'UTF-16LE',
    ];

    private const MAX_NON_ASCII_SHARE = 0.4;

    public static function codePageFor(?string $language): ?string
    {
        if ($language === null) {
            return null;
        }

        $language = strtolower(str_replace('_', '-', $language));

        foreach (self::CODE_PAGES as $codePage => $codes) {
            if (in_array($language, explode(' ', $codes), true)) {
                return $codePage;
            }
        }

        return null;
    }

    /**
     * @param string $format "srt", "ass" or "vtt"
     */
    public function decode(string $bytes, string $format, ?string $language = null, ?string $encoding = null): DecodedText
    {
        $markEncoding = null;

        foreach (self::MARKS as $mark => $name) {
            if (str_starts_with($bytes, $mark)) {
                $bytes        = substr($bytes, strlen($mark));
                $markEncoding = $name;
                break;
            }
        }

        if ($encoding !== null) {
            // The pattern keeps iconv suffixes such as //IGNORE out.
            if (preg_match('/^[A-Za-z0-9_-]+$/D', $encoding) !== 1) {
                throw new SubtitleException('Invalid encoding name.');
            }

            $encoding = strtoupper($encoding);

            // "UTF-16" with a mark: the mark, now removed, said which byte order.
            if ($markEncoding !== null && str_starts_with($markEncoding, $encoding)) {
                $encoding = $markEncoding;
            }

            return $this->convert($bytes, $encoding, 'requested');
        }

        if ($markEncoding !== null) {
            return $this->convert($bytes, $markEncoding, 'byte order mark');
        }

        $utf16 = $this->detectUtf16($bytes);

        if ($utf16 !== null) {
            return $this->convert($bytes, $utf16, 'byte pattern');
        }

        if (str_contains($bytes, "\0")) {
            throw new SubtitleException('The file is binary, not a text subtitle.');
        }

        if (mb_check_encoding($bytes, 'UTF-8')) {
            return new DecodedText($bytes, 'UTF-8', 'valid UTF-8');
        }

        if ($this->isDamagedUtf8($bytes)) {
            throw new SubtitleException('The file is UTF-8 with damaged bytes. Specify the encoding to override.');
        }

        $codePage = self::codePageFor($language);

        if ($codePage !== null) {
            return $this->convert($bytes, $codePage, 'language ' . $language);
        }

        if ($this->nonAsciiShare($bytes, $format) > self::MAX_NON_ASCII_SHARE) {
            throw new SubtitleException('The encoding cannot be determined. Specify the language or the encoding.');
        }

        return $this->convert($bytes, 'CP1252', 'assumed Western European');
    }

    private function convert(string $bytes, string $encoding, string $reason): DecodedText
    {
        // iconv, not mbstring: mbstring lacks several Windows code pages.
        $text = @iconv($encoding, 'UTF-8', $bytes);

        if ($text === false || ! mb_check_encoding($text, 'UTF-8')) {
            throw new SubtitleException(sprintf('The file is not valid %s (chosen by: %s).', $encoding, $reason));
        }

        return new DecodedText($text, $encoding, $reason);
    }

    /** Timestamps and line breaks leave many zero bytes, all on one side of each pair. */
    private function detectUtf16(string $bytes): ?string
    {
        $sample = substr($bytes, 0, 4096);
        $zeros  = [0, 0];

        for ($i = 0, $length = strlen($sample); $i < $length; $i++) {
            if ($sample[$i] === "\0") {
                $zeros[$i % 2]++;
            }
        }

        $total = $zeros[0] + $zeros[1];

        if (strlen($bytes) % 2 !== 0 || $total < strlen($sample) / 10 || max($zeros) < $total * 0.8) {
            return null;
        }

        return $zeros[1] > $zeros[0] ? 'UTF-16LE' : 'UTF-16BE';
    }

    /** Mostly well-formed multibyte sequences with a few stray bytes. */
    private function isDamagedUtf8(string $bytes): bool
    {
        $sequences = (int) preg_match_all(
            '/[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}/',
            $bytes,
        );
        $substitute = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        $stray = substr_count(mb_scrub($bytes, 'UTF-8'), "\u{FFFD}");
        mb_substitute_character($substitute);

        return $sequences > 3 * $stray;
    }

    /** Share of non-ASCII bytes among the letters of the spoken text. */
    private function nonAsciiShare(string $bytes, string $format): float
    {
        if ($format === 'ass') {
            preg_match_all('/^Dialogue:(?:[^,\r\n]*,){9}([^\r\n]*)/m', $bytes, $matches);
            $bytes = implode("\n", $matches[1]);
        }

        $bytes = (string) preg_replace('/<[^<>\n]*>|\{[^{}\n]*\}/', '', $bytes);
        $high  = (int) preg_match_all('/[\x80-\xFF]/', $bytes);
        $all   = $high + (int) preg_match_all('/[A-Za-z]/', $bytes);

        return $all === 0 ? 0.0 : $high / $all;
    }
}
