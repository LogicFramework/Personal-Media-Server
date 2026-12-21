<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

use Modules\Library\Services\MediaDetails;
use Modules\Playback\Services\Decision\MediaInfoMapper;
use Modules\Playback\Services\Grants\MediaPathResolver;
use Modules\Playback\Services\Hls\ImageSubtitle;
use RuntimeException;

/**
 * The picture subtitles that can be drawn into converted video (PLY-07), and
 * where the one a session chose is found. Read-only.
 */
class ImageSubtitles
{
    /** Formats of tracks inside a video, as FFprobe names them. */
    private const TRACKS = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle'];

    /** Formats of files beside a video => [extension, FFmpeg demuxer]. */
    private const FILES = ['pgs' => ['sup', 'sup'], 'vobsub' => ['idx', 'vobsub']];

    public function __construct(
        private readonly MediaDetails $details,
        private readonly MediaPathResolver $paths,
    ) {
    }

    /** @param array<string, mixed> $subtitle a subtitles row */
    public static function accepts(array $subtitle): bool
    {
        if (MediaInfoMapper::flag($subtitle['is_text'])) {
            return false;
        }

        $format = strtolower((string) $subtitle['format']);

        return match ($subtitle['source']) {
            'embedded' => in_array($format, self::TRACKS, true),
            'external' => isset(self::FILES[$format])
                && strtolower(pathinfo((string) $subtitle['relative_path'], PATHINFO_EXTENSION)) === self::FILES[$format][0],
            default => false,
        };
    }

    /**
     * What the session has to draw into the video; null when it chose no picture subtitle.
     *
     * @param object $session a playback_sessions row
     *
     * @throws RuntimeException when the chosen subtitle cannot be read
     */
    public function of(object $session): ?ImageSubtitle
    {
        if ($session->subtitle_id === null) {
            return null;
        }

        $subtitle = $this->details->subtitle((int) $session->subtitle_id);

        if ($subtitle === null || (int) $subtitle['media_file_id'] !== (int) $session->media_file_id || ! self::accepts($subtitle)) {
            return null;
        }

        $width = $this->width((int) $session->media_file_id);

        if ($subtitle['source'] === 'embedded') {
            return new ImageSubtitle(null, (int) $subtitle['stream_index'], width: $width);
        }

        $file = $this->details->file((int) $session->media_file_id);
        $path = $file === null ? null : $this->within($file, (string) $subtitle['relative_path']);
        $format = strtolower((string) $subtitle['format']);

        // FFmpeg opens the .sub beside a VobSub index by itself, so that one is checked as well.
        if ($path === null || ($format === 'vobsub' && ! $this->hasData($file, (string) $subtitle['relative_path']))) {
            throw new RuntimeException('The subtitle file is not available.');
        }

        return new ImageSubtitle($path, demuxer: self::FILES[$format][1], width: $width);
    }

    private function width(int $fileId): int
    {
        foreach ($this->details->streams($fileId) as $stream) {
            if ($stream['kind'] === 'video') {
                return (int) $stream['width'];
            }
        }

        return 0;
    }

    /**
     * Whether the data of a VobSub index is a file inside the media root, under
     * the name FFmpeg derives from the index.
     *
     * @param array<string, mixed> $file
     */
    private function hasData(array $file, string $index): bool
    {
        $extension = str_ends_with($index, '.IDX') ? 'SUB' : 'sub';

        return $this->within($file, substr($index, 0, -3) . $extension) !== null;
    }

    /** @param array<string, mixed> $file */
    private function within(array $file, string $name): ?string
    {
        return $this->paths->resolve($file['root_key'], ltrim($file['folder_path'] . '/' . $name, '/'))?->absolutePath;
    }
}
