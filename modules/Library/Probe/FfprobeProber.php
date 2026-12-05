<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

use JsonException;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessRunner;
use Modules\Library\Support\Languages;

final class FfprobeProber implements MediaProber
{
    private const TEXT_SUBTITLE_CODECS = [
        'ass', 'ssa', 'subrip', 'srt', 'webvtt', 'mov_text', 'text', 'microdvd',
        'subviewer', 'subviewer1', 'sami', 'realtext', 'stl', 'jacosub', 'mpl2', 'pjs', 'vplayer', 'ttml',
    ];

    private const IMAGE_SUBTITLE_CODECS = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle', 'xsub'];

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly string $binary = 'ffprobe',
        private readonly float $timeoutSeconds = 60.0,
    ) {
    }

    public function probe(string $path): MediaInfo
    {
        if (! str_starts_with($path, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $path) !== 1) {
            throw new ProbeException('The media path must be absolute.');
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new ProbeException('The file does not exist or cannot be read.');
        }

        // Only the file protocol: a playlist disguised as a video must not reach the network.
        $result = $this->runner->run([
            $this->binary,
            '-v', 'error',
            '-hide_banner',
            '-protocol_whitelist', 'file',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            '-i', 'file:' . $path,
        ], timeoutSeconds: $this->timeoutSeconds);

        if ($result->timedOut) {
            throw new ProbeException('FFprobe did not finish in time.');
        }

        if ($result->outputExceeded) {
            throw new ProbeException('FFprobe returned an implausible amount of data.');
        }

        // 126 and 127: the binary could not be executed.
        if ($result->exitCode === 126 || $result->exitCode === 127) {
            throw new ProcessException('FFprobe could not be executed: ' . $this->binary);
        }

        if ($result->exitCode < 0) {
            throw new ProbeException('FFprobe was terminated while reading the file.');
        }

        if ($result->exitCode !== 0) {
            throw new ProbeException($this->describeFailure($result->stderr, $path));
        }

        return $this->read($result->stdout);
    }

    private function describeFailure(string $stderr, string $path): string
    {
        $message = trim(str_replace(['file:' . $path, $path], basename($path), mb_scrub($stderr, 'UTF-8')));

        return $message === '' ? 'FFprobe could not read the file.' : 'FFprobe: ' . mb_substr($message, 0, 500);
    }

    private function read(string $json): MediaInfo
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (JsonException $e) {
            throw new ProbeException('FFprobe returned output that is not valid JSON.', previous: $e);
        }

        if (! is_array($data) || ! is_array($data['format'] ?? null) || ! is_array($data['streams'] ?? null)) {
            throw new ProbeException('FFprobe returned no format or stream information.');
        }

        $streams = [];

        foreach ($data['streams'] as $raw) {
            $stream = is_array($raw) ? $this->readStream($raw) : null;

            if ($stream !== null) {
                $streams[] = $stream;
            }
        }

        $format = $data['format'];
        $info   = new MediaInfo(
            (string) ($format['format_name'] ?? ''),
            $this->milliseconds($format['duration'] ?? null),
            $this->positiveInt($format['bit_rate'] ?? null),
            $streams,
        );

        if ($info->streamsOfKind(StreamKind::Video) === []) {
            throw new ProbeException('The file contains no video stream.');
        }

        return $info;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function readStream(array $raw): ?StreamInfo
    {
        $kind        = StreamKind::tryFrom((string) ($raw['codec_type'] ?? ''));
        $disposition = (array) ($raw['disposition'] ?? []);

        if ($kind === null || ! isset($raw['index']) || ($disposition['attached_pic'] ?? 0) === 1) {
            return null;
        }

        $tags    = array_change_key_case((array) ($raw['tags'] ?? []));
        $codec   = (string) ($raw['codec_name'] ?? 'unknown');
        $isVideo = $kind === StreamKind::Video;
        $label   = trim((string) ($tags['title'] ?? ''));
        $level   = (int) ($raw['level'] ?? 0);

        return new StreamInfo(
            index: (int) $raw['index'],
            kind: $kind,
            codec: $codec,
            profile: isset($raw['profile']) && $raw['profile'] !== 'unknown' ? (string) $raw['profile'] : null,
            level: $isVideo && $level > 0 ? $level : null,
            width: $isVideo ? $this->positiveInt($raw['width'] ?? null) : null,
            height: $isVideo ? $this->positiveInt($raw['height'] ?? null) : null,
            bitDepth: $isVideo ? $this->bitDepth($raw) : null,
            frameRate: $isVideo ? ($this->rate($raw['avg_frame_rate'] ?? null) ?? $this->rate($raw['r_frame_rate'] ?? null)) : null,
            hdrFormat: $isVideo ? $this->hdrFormat($raw) : null,
            channels: $kind === StreamKind::Audio ? $this->positiveInt($raw['channels'] ?? null) : null,
            language: Languages::normalize((string) ($tags['language'] ?? '')),
            label: $label === '' ? null : mb_substr($label, 0, 200),
            isDefault: ($disposition['default'] ?? 0) === 1,
            isForced: ($disposition['forced'] ?? 0) === 1,
            isHearingImpaired: ($disposition['hearing_impaired'] ?? 0) === 1,
            isTextSubtitle: $kind === StreamKind::Subtitle ? $this->isTextSubtitle($codec) : null,
        );
    }

    /** Null for a codec in neither list: the caller must not assume either. */
    private function isTextSubtitle(string $codec): ?bool
    {
        if (in_array($codec, self::TEXT_SUBTITLE_CODECS, true)) {
            return true;
        }

        return in_array($codec, self::IMAGE_SUBTITLE_CODECS, true) ? false : null;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function bitDepth(array $raw): ?int
    {
        $declared = $this->positiveInt($raw['bits_per_raw_sample'] ?? null);

        if ($declared !== null) {
            return $declared;
        }

        $format = (string) ($raw['pix_fmt'] ?? '');

        if ($format === '') {
            return null;
        }

        // yuv420p10le, gray12be, p010le, p016le; anything without a depth suffix is 8 bit.
        if (preg_match('/(?:p|gray)(9|10|12|14|16)(?:le|be)$/', $format, $match) === 1) {
            return (int) $match[1];
        }

        return preg_match('/^p[024](10|12|16)/', $format, $match) === 1 ? (int) $match[1] : 8;
    }

    /**
     * HDR10+ is reported as HDR10: telling them apart requires decoding frames.
     *
     * @param array<string, mixed> $raw
     */
    private function hdrFormat(array $raw): ?HdrFormat
    {
        foreach ((array) ($raw['side_data_list'] ?? []) as $sideData) {
            if (($sideData['side_data_type'] ?? '') === 'DOVI configuration record') {
                return HdrFormat::DolbyVision;
            }
        }

        return match ($raw['color_transfer'] ?? '') {
            'smpte2084'    => HdrFormat::Hdr10,
            'arib-std-b67' => HdrFormat::Hlg,
            default        => null,
        };
    }

    private function rate(mixed $value): ?float
    {
        if (! is_string($value) || preg_match('#^(\d+)/(\d+)$#', $value, $match) !== 1) {
            return null;
        }

        if ((int) $match[1] === 0 || (int) $match[2] === 0) {
            return null;
        }

        return round((int) $match[1] / (int) $match[2], 3);
    }

    private function milliseconds(mixed $seconds): ?int
    {
        return is_numeric($seconds) && (float) $seconds > 0 ? (int) round((float) $seconds * 1000) : null;
    }

    private function positiveInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
