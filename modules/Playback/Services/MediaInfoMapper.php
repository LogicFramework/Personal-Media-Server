<?php

declare(strict_types=1);

namespace Modules\Playback\Services;

use Modules\Library\Services\PlayableFile;
use Modules\Playback\Services\Decision\AudioStream;
use Modules\Playback\Services\Decision\CodecLevel;
use Modules\Playback\Services\Decision\CodecName;
use Modules\Playback\Services\Decision\MediaInfo;
use Modules\Playback\Services\Decision\SubtitleTrack;
use Modules\Playback\Services\Decision\VideoStream;

/**
 * Turns the stored probe results of a file (raw FFprobe values) into the input
 * of the decision engine.
 */
final class MediaInfoMapper
{
    /**
     * @param list<array<string, mixed>> $streams   media_streams rows
     * @param list<array<string, mixed>> $subtitles subtitles rows
     */
    public function map(PlayableFile $file, array $streams, array $subtitles): MediaInfo
    {
        $video = [];
        $audio = [];

        foreach ($streams as $stream) {
            if ($stream['kind'] === 'video') {
                $video[] = new VideoStream(
                    (int) $stream['stream_index'],
                    $stream['codec'],
                    $stream['profile'],
                    CodecLevel::fromProbe($stream['codec'], self::number($stream['level'])),
                    self::number($stream['width']),
                    self::number($stream['height']),
                    self::number($stream['bit_depth']),
                    $stream['hdr_format'],
                    self::flag($stream['is_default']),
                );
            } elseif ($stream['kind'] === 'audio') {
                $audio[] = new AudioStream(
                    (int) $stream['stream_index'],
                    $stream['codec'],
                    self::number($stream['channels']) ?? 2,
                    self::flag($stream['is_default']),
                    $stream['language'],
                );
            }
        }

        $tracks = array_map(
            static fn (array $row): SubtitleTrack => new SubtitleTrack((int) $row['id'], self::flag($row['is_text'])),
            $subtitles,
        );

        return new MediaInfo($this->container($file, $video, $audio), $video, $audio, $tracks);
    }

    /** A boolean as PostgreSQL returns it. */
    public static function flag(mixed $value): bool
    {
        return in_array($value, [true, 't', '1', 1], true);
    }

    /**
     * FFprobe names a family of formats ("matroska,webm", "mov,mp4,m4a,..."); the
     * file name and the codecs tell which member it is.
     *
     * @param list<VideoStream> $video
     * @param list<AudioStream> $audio
     */
    private function container(PlayableFile $file, array $video, array $audio): string
    {
        $names     = explode(',', strtolower((string) $file->container));
        $extension = strtolower(pathinfo($file->relativePath, PATHINFO_EXTENSION));

        if (in_array('matroska', $names, true)) {
            $isWebm = $extension === 'webm'
                && array_all($video, static fn (VideoStream $s): bool => in_array($s->codec, ['vp8', 'vp9', 'av1'], true))
                && array_all($audio, static fn (AudioStream $s): bool => in_array($s->codec, ['opus', 'vorbis'], true));

            return $isWebm ? 'webm' : 'mkv';
        }

        if (in_array('mp4', $names, true)) {
            return $extension === 'mov' ? 'mov' : 'mp4';
        }

        return CodecName::container($names[0]);
    }

    private static function number(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
