<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use InvalidArgumentException;

/**
 * Builds the FFmpeg argument list for HLS remux and audio-only transcode.
 * Video is always copied: video transcoding is not implemented here.
 */
final class FfmpegCommand
{
    private const SEGMENT_SECONDS    = '6';
    private const MAX_CHANNELS       = 6;
    private const BITRATE_PER_CHANNEL = 64;

    /**
     * How far past the keyframe FFmpeg is told to seek. For containers such as
     * Matroska with B-frames it seeks 3/23 s (130 ms) before the given time, so
     * anything smaller starts one keyframe early.
     */
    private const SEEK_MARGIN_MS = 140;

    public function __construct(
        private readonly string $ffmpegPath,
        private readonly float $readRate,
        private readonly int $burstSeconds,
    ) {
    }

    /**
     * @param int|null $maxChannels most channels transcoded audio may have; null for the default of 5.1
     *
     * @return list<string>
     */
    public function hls(
        string $input,
        string $outputDirectory,
        string $mode,
        MediaInfo $info,
        ?int $audioStream,
        int $offsetMs,
        ?int $maxChannels = null,
    ): array {
        if (! in_array($mode, ['remux', 'audio_transcode'], true)) {
            throw new InvalidArgumentException('Unsupported streaming mode.');
        }

        $audioStream ??= array_key_first($info->audioChannels);

        $command = [$this->ffmpegPath, '-hide_banner', '-nostdin', '-loglevel', 'error'];

        if ($this->readRate > 0) {
            array_push($command, '-readrate', (string) $this->readRate, '-readrate_initial_burst', (string) $this->burstSeconds);
        }

        if ($offsetMs > 0) {
            // Accurate seeking would cut transcoded audio at this time, while
            // the copied video begins at the keyframe before it.
            array_push($command, '-noaccurate_seek', '-ss', sprintf('%.3f', ($offsetMs + self::SEEK_MARGIN_MS) / 1000));
        }

        // "file:" stops names being read as options or URLs.
        array_push($command, '-protocol_whitelist', 'file', '-i', 'file:' . $input, '-map', '0:v:0');

        if ($audioStream !== null) {
            array_push($command, '-map', '0:' . $audioStream);
        }

        array_push($command, '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1', '-c:v', 'copy');

        if ($info->videoCodec === 'hevc') {
            array_push($command, '-tag:v', 'hvc1');
        }

        if ($audioStream !== null) {
            if ($mode === 'remux') {
                array_push($command, '-c:a', 'copy');
            } else {
                $ceiling  = min(self::MAX_CHANNELS, $maxChannels ?? self::MAX_CHANNELS);
                $channels = min($ceiling, $info->audioChannels[$audioStream] ?? 2);
                array_push(
                    $command,
                    '-c:a', 'aac',
                    // Maps side-channel 5.1 and larger layouts onto layouts players expect.
                    '-af', 'aformat=channel_layouts=' . ($ceiling < self::MAX_CHANNELS ? 'mono|stereo' : 'mono|stereo|5.1'),
                    '-b:a', ($channels * self::BITRATE_PER_CHANNEL) . 'k',
                );
            }
        }

        array_push(
            $command,
            '-f', 'hls',
            '-hls_time', self::SEGMENT_SECONDS,
            '-hls_playlist_type', 'event',
            '-hls_segment_type', 'fmp4',
            '-hls_flags', 'independent_segments+temp_file',
            '-hls_fmp4_init_filename', 'init.mp4',
            '-hls_segment_filename', $outputDirectory . '/seg%05d.m4s',
            $outputDirectory . '/index.m3u8',
        );

        return $command;
    }
}
