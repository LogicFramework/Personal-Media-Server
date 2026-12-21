<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Decision;

use Closure;
use Modules\Identity\Services\Profile;
use Modules\Library\Support\Languages;

/**
 * The tracks the player starts with, from the languages and the subtitle mode of
 * a profile. A null answer leaves the file as it is: its default audio track and
 * no subtitle.
 */
final class PreferredTracks
{
    /**
     * An audio track is only named when the default one is in another language,
     * because choosing one can cost the file its Direct Play.
     *
     * @param list<array<string, mixed>> $streams media_streams rows, in file order
     */
    public static function audio(Profile $profile, array $streams): ?int
    {
        $wanted = self::language($profile->preferredAudioLang);
        $tracks = self::audioTracks($streams);

        if ($wanted === null || $tracks === [] || self::language(self::defaultTrack($tracks)['language']) === $wanted) {
            return null;
        }

        foreach ($tracks as $track) {
            if (self::language($track['language']) === $wanted) {
                return (int) $track['stream_index'];
            }
        }

        return null;
    }

    /**
     * "always": a full subtitle in the subtitle language. "forced": only the
     * forced one, in the subtitle language or else the language that is heard.
     *
     * @param list<array<string, mixed>>        $streams     media_streams rows
     * @param list<array<string, mixed>>        $subtitles   subtitles rows
     * @param Closure(array<string, mixed>): bool $deliverable whether a subtitle can be shown as WebVTT
     * @param int|null                          $audio       the answer of audio()
     */
    public static function subtitle(Profile $profile, array $streams, array $subtitles, Closure $deliverable, ?int $audio): ?int
    {
        if ($profile->subtitleMode === 'off') {
            return null;
        }

        $forced = $profile->subtitleMode === 'forced';
        $wanted = self::language($profile->preferredSubtitleLang);

        if ($wanted === null && $forced) {
            $tracks = self::audioTracks($streams);
            $named  = array_column($tracks, null, 'stream_index');
            $heard  = $audio === null ? ($tracks === [] ? null : self::defaultTrack($tracks)) : ($named[$audio] ?? null);
            $wanted = self::language($heard['language'] ?? null);
        }

        if ($wanted === null) {
            return null;
        }

        $best = null;
        $rank = PHP_INT_MAX;

        foreach ($subtitles as $row) {
            $isForced = MediaInfoMapper::flag($row['is_forced']);

            if (self::language($row['language']) !== $wanted || ($forced && ! $isForced) || ! $deliverable($row)) {
                continue;
            }

            // A full subtitle before a forced one, a plain one before one for the hard of hearing.
            $its = ($isForced ? 2 : 0) + (MediaInfoMapper::flag($row['is_sdh']) ? 1 : 0);

            if ($its < $rank) {
                [$best, $rank] = [(int) $row['id'], $its];
            }
        }

        return $best;
    }

    /** "pt-BR", "por" and "Portuguese" are the same language to a viewer. */
    private static function language(mixed $code): ?string
    {
        $base = explode('-', (string) $code, 2)[0];

        return $base === '' ? null : (Languages::normalize($base) ?? strtolower($base));
    }

    /**
     * @param list<array<string, mixed>> $streams
     *
     * @return list<array<string, mixed>>
     */
    private static function audioTracks(array $streams): array
    {
        return array_values(array_filter($streams, static fn (array $s): bool => $s['kind'] === 'audio'));
    }

    /**
     * As the decision engine picks it: the flagged default, otherwise the first.
     *
     * @param non-empty-list<array<string, mixed>> $tracks
     *
     * @return array<string, mixed>
     */
    private static function defaultTrack(array $tracks): array
    {
        foreach ($tracks as $track) {
            if (MediaInfoMapper::flag($track['is_default'])) {
                return $track;
            }
        }

        return $tracks[0];
    }
}
