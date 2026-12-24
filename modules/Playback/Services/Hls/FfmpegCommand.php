<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Hls;

use InvalidArgumentException;
use Modules\Playback\Services\Hls\VideoEncoder;

/**
 * Builds the FFmpeg argument list of an HLS stream: remux, audio-only transcode
 * or video transcode (H.264 and AAC). Only the last one touches the video.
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
        private readonly string $accelDevice = '/dev/dri/renderD128',
        private readonly int $threads = 0,
    ) {
    }

    /**
     * @param int|null           $maxChannels most channels transcoded audio may have; null for the default of 5.1
     * @param VideoEncoding|null $video       how to convert the video; required for video_transcode, else null
     * @param int                $offsetMs    where the run begins: a keyframe unless the video is converted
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
        ?VideoEncoding $video = null,
    ): array {
        if (! in_array($mode, ['remux', 'audio_transcode', 'video_transcode'], true) || ($mode === 'video_transcode') !== ($video !== null)) {
            throw new InvalidArgumentException('Unsupported streaming mode.');
        }

        $audioStream ??= array_key_first($info->audioChannels);

        $command = [$this->ffmpegPath, '-hide_banner', '-nostdin', '-loglevel', 'error'];

        if ($video?->encoder === VideoEncoder::Vaapi) {
            array_push($command, '-vaapi_device', $this->accelDevice);
        }

        if ($this->readRate > 0) {
            array_push($command, '-readrate', (string) $this->readRate, '-readrate_initial_burst', (string) $this->burstSeconds);
        }

        if ($video !== null) {
            // Decodes on the graphics card where it can; FFmpeg does it itself otherwise.
            if ($video->encoder === VideoEncoder::Vaapi) {
                array_push($command, '-hwaccel', 'vaapi', '-hwaccel_device', $this->accelDevice);
            } elseif ($video->encoder === VideoEncoder::Nvenc) {
                array_push($command, '-hwaccel', 'cuda');
            }

            if ($this->threads > 0) {
                array_push($command, '-threads', (string) $this->threads);
            }

            // Converted video can start anywhere: FFmpeg decodes up to the position and drops what precedes it.
            if ($offsetMs > 0) {
                array_push($command, '-ss', sprintf('%.3f', $offsetMs / 1000));
            }
        } elseif ($offsetMs > 0) {
            // Accurate seeking would cut transcoded audio at this time, while
            // the copied video begins at the keyframe before it.
            array_push($command, '-noaccurate_seek', '-ss', sprintf('%.3f', ($offsetMs + self::SEEK_MARGIN_MS) / 1000));
        }

        // "file:" stops names being read as options or URLs.
        array_push($command, '-protocol_whitelist', 'file', '-i', 'file:' . $input);

        $subtitle = $video?->subtitle;

        if ($subtitle?->path !== null) {
            // FFmpeg counts a subtitle file from its first cue, and seeking in it
            // would drop the cue on screen: it is read whole and moved instead.
            array_push(
                $command,
                '-itsoffset', sprintf('%.3f', ($subtitle->startMs - $offsetMs) / 1000),
                '-f', (string) $subtitle->demuxer,
                '-protocol_whitelist', 'file',
                '-i', 'file:' . $subtitle->path,
            );
        }

        if ($video === null) {
            array_push($command, '-map', '0:v:0');
        } else {
            array_push($command, '-filter_complex', $this->filters($video), '-map', '[video]');
        }

        if ($audioStream !== null) {
            array_push($command, '-map', '0:' . $audioStream);
        }

        array_push($command, '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1');

        if ($video === null) {
            array_push($command, '-c:v', 'copy');

            if ($info->videoCodec === 'hevc') {
                array_push($command, '-tag:v', 'hvc1');
            }
        } else {
            array_push($command, ...$this->encoder($video->encoder, $video->maxHeight));
            // A keyframe where every segment begins, so segments are equally long.
            array_push($command, '-force_key_frames', 'expr:gte(t,n_forced*' . self::SEGMENT_SECONDS . ')');

            if ($this->threads > 0) {
                array_push($command, '-threads', (string) $this->threads);
            }
        }

        if ($audioStream !== null) {
            if ($mode === 'remux') {
                array_push($command, '-c:a', 'copy');

                // AAC from MPEG-TS carries ADTS headers, which MP4 cannot hold; other
                // AAC passes through unchanged. The filter accepts no other codec.
                if (in_array($audioStream, $info->aacStreams, true)) {
                    array_push($command, '-bsf:a', 'aac_adtstoasc');
                }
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

    /**
     * Encodes a moment of a generated picture and throws it away: whether this
     * encoder works on this machine at all.
     *
     * @return list<string>
     */
    public function encoderTest(VideoEncoder $encoder): array
    {
        $command = [$this->ffmpegPath, '-hide_banner', '-nostdin', '-loglevel', 'error'];

        if ($encoder === VideoEncoder::Vaapi) {
            array_push($command, '-vaapi_device', $this->accelDevice);
        }

        array_push(
            $command,
            '-f', 'lavfi', '-i', 'color=black:size=320x240:rate=25:duration=0.2',
            '-vf', $this->pixels($encoder),
            ...$this->encoder($encoder, 720),
        );
        array_push($command, '-f', 'null', '-');

        return $command;
    }

    /** Deinterlace where flagged, draw the subtitle, fit the box, hand over to the encoder. */
    private function filters(VideoEncoding $video): string
    {
        $filters = '[0:v:0]yadif=deint=interlaced,';

        if ($video->subtitle !== null) {
            $track = $video->subtitle->path === null ? '[0:' . $video->subtitle->streamIndex . ']' : '[1:s:0]';
            // The subtitle's canvas is brought to the picture's width and sits on
            // its bottom edge, which also holds for cropped and DVD pictures.
            // The width is a number: scaling by reference to the video makes
            // FFmpeg hold the whole video in memory while it waits for a cue.
            $width = $video->subtitle->width;
            $size  = $width > 0 ? 'scale=' . $width . ':-2' : 'null';
            $filters .= 'null[picture];' . $track . $size . '[cues];'
                . '[picture][cues]overlay=x=0:y=H-h:eof_action=pass:repeatlast=0,';
        }

        $height = $video->maxHeight;
        $width  = (int) round($height * 16 / 9 / 2) * 2;

        return $filters . "scale=w='min(iw,{$width})':h='min(ih,{$height})':force_original_aspect_ratio=decrease:force_divisible_by=2,"
            . $this->pixels($video->encoder) . '[video]';
    }

    /** The pixel format each encoder takes: 8-bit 4:2:0, uploaded to the card for VAAPI. */
    private function pixels(VideoEncoder $encoder): string
    {
        return $encoder === VideoEncoder::Vaapi ? 'format=nv12,hwupload' : 'format=yuv420p';
    }

    /**
     * One rendition: H.264 High with the bitrate capped by the picture's height.
     *
     * @return list<string>
     */
    private function encoder(VideoEncoder $encoder, int $height): array
    {
        $kilobits = match (true) {
            $height <= 480 => 2500,
            $height <= 720 => 4500,
            default        => 8000,
        };
        $limits = ['-maxrate', $kilobits . 'k', '-bufsize', ($kilobits * 2) . 'k'];
        $target = (int) ($kilobits * 0.75) . 'k';

        return match ($encoder) {
            VideoEncoder::Software => ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-sc_threshold', '0', '-profile:v', 'high', ...$limits],
            VideoEncoder::Vaapi    => ['-c:v', 'h264_vaapi', '-b:v', $target, '-profile:v', 'high', ...$limits],
            VideoEncoder::Nvenc    => ['-c:v', 'h264_nvenc', '-preset', 'p4', '-rc', 'vbr', '-cq', '23', '-b:v', $target, '-forced-idr', '1', '-profile:v', 'high', ...$limits],
        };
    }
}
