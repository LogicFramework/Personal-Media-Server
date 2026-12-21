<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

use InvalidArgumentException;
use Modules\Library\Process\ProcessException;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Process\ProcessRunner;

/**
 * Converts external and embedded text subtitles to UTF-8 WebVTT in the cache.
 * An ASS/SSA source is also kept beside it as UTF-8 ASS, which the web player
 * draws with its styles (styledPath()). CLI only. Sources are only read; every
 * file written is inside the cache, and a cache that overlaps a media root is refused.
 */
final class SubtitleConverter
{
    /** Raise when the output for an unchanged source would differ. */
    private const VERSION = 1;

    private const MAX_SUBTITLE_BYTES = 20 * 1_048_576;

    private const CONVERT_TIMEOUT = 60;

    private const PROBE_TIMEOUT = 60;

    /** FFprobe's answer and FFmpeg's messages are small; anything larger is a fault. */
    private const MAX_OUTPUT_BYTES = 1_048_576;

    /** File extension => FFmpeg demuxer. Forced, so content cannot pick another one. */
    private const EXTERNAL = ['srt' => 'srt', 'ass' => 'ass', 'ssa' => 'ass', 'vtt' => 'webvtt'];

    private const CONTAINERS = ['mkv' => 'matroska', 'mks' => 'matroska', 'webm' => 'matroska', 'mp4' => 'mov', 'm4v' => 'mov', 'mov' => 'mov'];

    /** Text codec => [FFmpeg output codec, intermediate format] */
    private const TEXT_CODECS = [
        'subrip'   => ['copy', 'srt'],
        'ass'      => ['copy', 'ass'],
        'ssa'      => ['copy', 'ass'],
        'mov_text' => ['srt', 'srt'],
        'text'     => ['srt', 'srt'],
        'webvtt'   => ['webvtt', 'vtt'],
    ];

    /**
     * @param list<string> $mediaRoots folders that must never be written to
     */
    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly string $cachePath,
        private readonly array $mediaRoots,
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly string $ffprobe = 'ffprobe',
        private readonly int $extractTimeout = 1800,
        private readonly SubtitleDecoder $decoder = new SubtitleDecoder(),
    ) {
        if ($mediaRoots === []) {
            throw new InvalidArgumentException('Configure the media roots, so the cache can be checked against them.');
        }
    }

    /** Formats whose original text is kept for styled rendering. */
    public const STYLED = ['ass', 'ssa'];

    /** The UTF-8 ASS kept beside a converted WebVTT file of an ASS/SSA source. */
    public static function styledPath(string $webVttPath): string
    {
        return preg_replace('/\.vtt$/D', '', $webVttPath) . '.ass';
    }

    /** Whether convertFile() accepts a file with this name. */
    public static function acceptsFile(string $path): bool
    {
        return isset(self::EXTERNAL[strtolower(pathinfo($path, PATHINFO_EXTENSION))]);
    }

    /** Whether extractTrack() accepts a stream of this codec in a video with this name. */
    public static function acceptsStream(string $videoPath, string $codec): bool
    {
        return isset(self::CONTAINERS[strtolower(pathinfo($videoPath, PATHINFO_EXTENSION))], self::TEXT_CODECS[strtolower($codec)]);
    }

    /**
     * Converts a .srt, .ass, .ssa or .vtt file.
     */
    public function convertFile(string $path, ?string $language = null, ?string $encoding = null): ConvertedSubtitle
    {
        $source = $this->source($path);
        $format = $this->extension($source);

        if (! isset(self::EXTERNAL[$format])) {
            throw new SubtitleException('Unsupported subtitle file type.');
        }

        $language ??= $this->languageFromName($source);
        $target = $this->target($source, ['file', $language, $encoding]);

        // A file converted before styled copies were kept is converted again.
        if (is_file($target) && (! in_array($format, self::STYLED, true) || is_file(self::styledPath($target)))) {
            return new ConvertedSubtitle($target, true);
        }

        return $this->toWebVtt($source, $format === 'ssa' ? 'ass' : $format, $target, $language, $encoding);
    }

    /**
     * Extracts one text subtitle stream of a video. Reads the whole file.
     */
    public function extractTrack(string $path, int $index, ?string $language = null, ?string $encoding = null): ConvertedSubtitle
    {
        $source = $this->source($path);
        $target = $this->target($source, ['stream', $index, $language, $encoding]);

        if (is_file($target) && is_file(self::styledPath($target))) {
            return new ConvertedSubtitle($target, true);
        }

        $track = null;

        foreach ($this->tracks($source) as $candidate) {
            if ($candidate->index === $index) {
                $track = $candidate;
                break;
            }
        }

        if ($track === null) {
            throw new SubtitleException("Stream {$index} is not a subtitle stream of this file.");
        }

        if (! $track->isText) {
            throw new SubtitleException("Stream {$index} ({$track->codec}) is not a supported text subtitle. Image subtitles cannot be converted.");
        }

        [$codec, $format] = self::TEXT_CODECS[$track->codec];

        // Only an ASS track converted before styled copies were kept needs the work again.
        if (is_file($target) && $format !== 'ass') {
            return new ConvertedSubtitle($target, true);
        }

        $intermediate = $this->temporary($target, $format);

        try {
            $this->ffmpeg(
                $this->container($source),
                $source,
                ['-map', '0:' . $index, '-c:s', $codec],
                $format === 'vtt' ? 'webvtt' : $format,
                $intermediate,
                $this->extractTimeout,
            );

            return $this->toWebVtt($intermediate, $format, $target, $language ?? $track->language, $encoding);
        } finally {
            $this->remove($intermediate);
        }
    }

    /**
     * @return list<SubtitleStream>
     */
    public function tracks(string $path): array
    {
        $source = $this->source($path);
        $result = $this->run([
            $this->ffprobe, '-v', 'error',
            '-protocol_whitelist', 'file',
            '-f', $this->container($source),
            '-select_streams', 's',
            '-show_entries', 'stream=index,codec_name:stream_tags=language,title:stream_disposition=forced',
            '-of', 'json',
            '-i', 'file:' . $source,
        ], self::PROBE_TIMEOUT);

        $data = json_decode($result->stdout, true);

        if ($result->exitCode !== 0 || ! is_array($data)) {
            throw new SubtitleException('FFprobe could not read the file: ' . $this->lastLine($result->stderr));
        }

        $tracks = [];

        foreach ($data['streams'] ?? [] as $stream) {
            $codec    = (string) ($stream['codec_name'] ?? 'unknown');
            $tracks[] = new SubtitleStream(
                (int) $stream['index'],
                $codec,
                $stream['tags']['language'] ?? null,
                $stream['tags']['title'] ?? null,
                (bool) ($stream['disposition']['forced'] ?? false),
                isset(self::TEXT_CODECS[$codec]),
            );
        }

        return $tracks;
    }

    /** Language suffix of names such as "Movie.ar.forced.srt". */
    public function languageFromName(string $path): ?string
    {
        $parts = explode('.', pathinfo($path, PATHINFO_FILENAME));

        while (count($parts) > 1 && in_array(strtolower(end($parts)), ['forced', 'sdh', 'cc', 'default'], true)) {
            array_pop($parts);
        }

        $last = strtolower(end($parts));

        return count($parts) > 1 && SubtitleDecoder::codePageFor($last) !== null ? $last : null;
    }

    private function toWebVtt(string $input, string $format, string $target, ?string $language, ?string $encoding): ConvertedSubtitle
    {
        $decoded = $this->decoder->decode($this->read($input), $format, $language, $encoding);
        $text    = $format === 'ass' ? SubtitleMarkup::prepareAss($decoded->text) : $decoded->text;
        $utf8    = $this->temporary($target, $format);
        $output  = $this->temporary($target, 'vtt');

        try {
            // FFmpeg only ever sees clean UTF-8: given UTF-16 or a wrong code
            // page it drops cues and still exits successfully.
            $this->write($utf8, $text);
            $this->ffmpeg(self::EXTERNAL[$format], $utf8, ['-map', '0:s:0', '-c:s', 'webvtt'], 'webvtt', $output, self::CONVERT_TIMEOUT);

            [$vtt, $cues] = SubtitleMarkup::cleanWebVtt($this->read($output));

            // FFmpeg also exits successfully for input it understood nothing of.
            if ($cues === 0) {
                throw new SubtitleException('No subtitle cues were found.');
            }

            $this->write($output, $vtt);

            // The styled copy first: a WebVTT file in place means both are there.
            if ($format === 'ass') {
                $this->write($utf8, $decoded->text);

                if (! rename($utf8, self::styledPath($target))) {
                    throw new SubtitleException('Could not store the result in the cache.');
                }
            }

            // Atomic: readers never see a partial file.
            if (! rename($output, $target)) {
                throw new SubtitleException('Could not store the result in the cache.');
            }
        } finally {
            $this->remove($utf8);
            $this->remove($output);
        }

        return new ConvertedSubtitle($target, false, $decoded->encoding, $decoded->reason, $cues);
    }

    /**
     * @param list<string> $options
     */
    private function ffmpeg(string $demuxer, string $input, array $options, string $muxer, string $output, int $timeout): void
    {
        $result = $this->run([
            $this->ffmpeg, '-nostdin', '-hide_banner', '-v', 'error', '-y',
            // The prefix and the whitelist stop a name or content from being read as a URL.
            '-protocol_whitelist', 'file',
            '-f', $demuxer,
            '-i', 'file:' . $input,
            ...$options,
            '-f', $muxer,
            'file:' . $output,
        ], $timeout);

        if ($result->exitCode !== 0) {
            throw new SubtitleException('FFmpeg failed: ' . $this->lastLine($result->stderr));
        }

        if (str_contains($result->stderr, 'Error decoding subtitles')) {
            throw new SubtitleException('FFmpeg could not decode every subtitle event.');
        }
    }

    private function source(string $path): string
    {
        $real = str_contains($path, "\0") ? false : realpath($path);

        if ($real === false || ! is_file($real) || ! is_readable($real)) {
            throw new SubtitleException('The source file does not exist or cannot be read.');
        }

        return $real;
    }

    private function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private function container(string $path): string
    {
        return self::CONTAINERS[$this->extension($path)]
            ?? throw new SubtitleException('Unsupported video container.');
    }

    /**
     * Cache file for this source in its current state. The name is a hash, so no
     * part of the output path comes from the media library.
     *
     * @param list<int|string|null> $variant
     */
    private function target(string $source, array $variant): string
    {
        clearstatcache(true, $source);
        $key       = hash('sha256', json_encode([self::VERSION, $source, filesize($source), filemtime($source), $variant], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $directory = rtrim($this->cachePath, '/') . '/subtitles/' . substr($key, 0, 2);

        // Before mkdir, which would otherwise already write to the wrong place.
        $this->assertOutsideMedia($directory);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new SubtitleException('Could not create the cache folder.');
        }

        return $directory . '/' . $key . '.vtt';
    }

    private function assertOutsideMedia(string $directory): void
    {
        $resolved = $this->resolve($directory);

        foreach ($this->mediaRoots as $root) {
            $root = $this->resolve($root);

            if (str_starts_with($resolved . '/', rtrim($root, '/') . '/') || str_starts_with($root . '/', $resolved . '/')) {
                throw new SubtitleException('The cache folder overlaps a media folder.');
            }
        }
    }

    /** realpath() for a path whose last folders may not exist yet. */
    private function resolve(string $path): string
    {
        if (! str_starts_with($path, '/') || array_intersect(explode('/', $path), ['.', '..']) !== []) {
            throw new SubtitleException('Cache and media paths must be absolute and without "." or "..".');
        }

        $missing = [];

        while (($real = realpath($path)) === false) {
            if (is_link($path)) {
                throw new SubtitleException('The cache path contains a broken link.');
            }

            array_unshift($missing, basename($path));
            $path = dirname($path);
        }

        return implode('/', [rtrim($real, '/'), ...$missing]) ?: '/';
    }

    private function temporary(string $target, string $extension): string
    {
        return $target . '.' . bin2hex(random_bytes(6)) . '.tmp.' . $extension;
    }

    private function read(string $path): string
    {
        clearstatcache(true, $path);

        if (filesize($path) > self::MAX_SUBTITLE_BYTES) {
            throw new SubtitleException('The subtitle is too large.');
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new SubtitleException('Could not read the subtitle.');
        }

        return $content;
    }

    private function write(string $path, string $content): void
    {
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new SubtitleException('Could not write to the cache. Is the disk full?');
        }
    }

    private function remove(string $temporary): void
    {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }

    /**
     * Runs FFmpeg or FFprobe; whatever stops it becomes a SubtitleException, as the job expects.
     *
     * @param non-empty-list<string> $command
     */
    private function run(array $command, int $timeoutSeconds): ProcessResult
    {
        try {
            $result = $this->processes->run($command, timeoutSeconds: $timeoutSeconds, maxOutputBytes: self::MAX_OUTPUT_BYTES);
        } catch (ProcessException $e) {
            throw new SubtitleException($e->getMessage(), 0, $e);
        }

        if ($result->timedOut) {
            throw new SubtitleException(sprintf('%s exceeded the limit of %d s.', $command[0], $timeoutSeconds));
        }

        if ($result->outputExceeded) {
            throw new SubtitleException(sprintf('%s wrote more than %d bytes.', $command[0], self::MAX_OUTPUT_BYTES));
        }

        return $result;
    }

    private function lastLine(string $stderr): string
    {
        $lines = preg_split('/\R/', trim($stderr)) ?: [];

        return (string) end($lines);
    }
}
