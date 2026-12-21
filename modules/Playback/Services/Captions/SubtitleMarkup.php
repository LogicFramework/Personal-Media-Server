<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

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
                // From a block that starts drawing up to the block that ends it. Every part is
                // possessive or stays inside one pair of braces, so a hostile line costs linear time.
                $text = preg_replace(
                    '/\{(?=[^{}]*\\\\p[1-9])[^{}]*+\}(?:[^{]++|(?!\{(?=[^{}]*+\})[^{}]*\\\\p0)\{)*+/',
                    '',
                    $line[0],
                );

                return str_replace('\h', "\u{00A0}", $text ?? $line[0]);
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

    /**
     * Moves the cues of a cleaned WebVTT document onto the timeline of an HLS run
     * that starts $offsetMs into the file (actual_offset_ms). Cues over before
     * the run begins are dropped; one already showing starts with the run.
     */
    public static function shiftWebVtt(string $vtt, int $offsetMs): string
    {
        $blocks = explode("\n\n", rtrim($vtt, "\n"));
        $result = [array_shift($blocks)];

        foreach ($blocks as $block) {
            [$timing, $text] = array_pad(explode("\n", $block, 2), 2, '');

            if (preg_match('/^(\S+) --> (\S+)(.*)$/', $timing, $parts) !== 1) {
                continue;
            }

            $end = self::milliseconds($parts[2]) - $offsetMs;

            if ($end > 0) {
                $start    = max(0, self::milliseconds($parts[1]) - $offsetMs);
                $result[] = self::timestamp($start) . ' --> ' . self::timestamp($end) . $parts[3] . "\n" . $text;
            }
        }

        return implode("\n\n", $result) . "\n";
    }

    private static function milliseconds(string $timestamp): int
    {
        $seconds = 0.0;

        foreach (explode(':', $timestamp) as $part) {
            $seconds = $seconds * 60 + (float) $part;
        }

        return (int) round($seconds * 1000);
    }

    private static function timestamp(int $milliseconds): string
    {
        return sprintf(
            '%02d:%02d:%02d.%03d',
            intdiv($milliseconds, 3_600_000),
            intdiv($milliseconds, 60_000) % 60,
            intdiv($milliseconds, 1000) % 60,
            $milliseconds % 1000,
        );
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
