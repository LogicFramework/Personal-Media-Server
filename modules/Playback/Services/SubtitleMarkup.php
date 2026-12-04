<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

/**
 * Repairs what FFmpeg's WebVTT conversion leaves behind.
 */
final class SubtitleMarkup
{
    private const TIMING = '/^(?:\d+:)?\d{2}:\d{2}\.\d{3} --> (?:\d+:)?\d{2}:\d{2}\.\d{3}/';

    /**
     * Before conversion: FFmpeg would show ASS vector drawing commands as text
     * and keep the hard space marker.
     */
    public static function prepareAss(string $ass): string
    {
        return (string) preg_replace_callback(
            '/^Dialogue:[^\r\n]*/m',
            static function (array $line): string {
                $text = preg_replace('/\{[^{}]*\\\\p[1-9][^{}]*\}.*?(?=\{[^{}]*\\\\p0[^{}]*\}|$)/', '', $line[0]);

                return str_replace('\h', "\u{00A0}", (string) $text);
            },
            $ass,
        );
    }

    /**
     * After conversion: FFmpeg does not escape cue text and can emit empty lines
     * inside a cue, which would end the cue early. Cues left without text are
     * dropped. Only bold, italic and underline tags survive.
     *
     * @return array{string, int} the WebVTT document and its number of cues
     */
    public static function cleanWebVtt(string $vtt): array
    {
        $cues   = [];
        $timing = null;
        $lines  = [];

        // The trailing sentinel flushes the last cue.
        foreach ([...preg_split('/\R/u', $vtt) ?: [], null] as $line) {
            if ($line === null || preg_match(self::TIMING, $line) === 1) {
                if ($timing !== null && $lines !== []) {
                    $cues[] = $timing . "\n" . implode("\n", $lines);
                }

                $timing = $line;
                $lines  = [];
            } elseif ($timing !== null && trim($line) !== '') {
                $lines[] = self::escape($line);
            }
        }

        return ["WEBVTT\n\n" . implode("\n\n", $cues) . "\n", count($cues)];
    }

    private static function escape(string $line): string
    {
        $parts = preg_split('~(</?[biu]>)~', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($parts as $index => $part) {
            // Odd entries are the captured tags.
            if ($index % 2 === 0) {
                $part          = (string) preg_replace('/&(?!(?:amp|lt|gt|nbsp|lrm|rlm|#\d+|#x[0-9A-Fa-f]+);)/', '&amp;', $part);
                $parts[$index] = str_replace(['<', '>'], ['&lt;', '&gt;'], $part);
            }
        }

        return implode('', $parts);
    }
}
