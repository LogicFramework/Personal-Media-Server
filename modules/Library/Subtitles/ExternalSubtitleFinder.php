<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

/**
 * Finds the subtitle files that belong to a video: same base name in the same
 * folder, or in a "Subs" folder (docs/STREAMING.md section 7). Only lists
 * directories; no file is opened or changed.
 */
final class ExternalSubtitleFinder
{
    private const VIDEO_EXTENSIONS = [
        'avi', 'flv', 'm2ts', 'm4v', 'mkv', 'mov', 'mp4', 'mpeg', 'mpg', 'mts', 'ogm', 'ogv', 'ts', 'webm', 'wmv',
    ];

    private const SUBTITLE_FOLDERS = ['sub', 'subs', 'subtitle', 'subtitles'];

    /** The character that may separate the video's name from the tags. */
    private const SEPARATORS = ['.', '_', '-', ' ', '[', '('];

    /**
     * @param string $videoPath Absolute path of the video file.
     *
     * @return list<ExternalSubtitle> Ordered by path.
     *
     * @throws SubtitleDiscoveryException when a folder cannot be listed.
     */
    public function find(string $videoPath): array
    {
        $videoPath = str_replace('\\', '/', $videoPath);
        $slash     = strrpos($videoPath, '/');

        if ($slash === false) {
            throw new SubtitleDiscoveryException('The video path must be absolute.');
        }

        $folder  = substr($videoPath, 0, $slash);
        $base    = mb_strtolower($this->stem(substr($videoPath, $slash + 1)));
        $entries = $this->list($folder);

        // Every video next to this one competes for the subtitles: "Film 2.srt" is not "Film"'s.
        $videos = [$base => true];

        foreach ($entries as $entry) {
            if (in_array($this->extension($entry), self::VIDEO_EXTENSIONS, true) && is_file($folder . '/' . $entry)) {
                $videos[mb_strtolower($this->stem($entry))] = true;
            }
        }

        $videos = array_map(strval(...), array_keys($videos));
        $found  = $this->inFolder($folder, '', $entries, $base, $videos, false);

        foreach ($entries as $entry) {
            if (! in_array(mb_strtolower($entry), self::SUBTITLE_FOLDERS, true) || ! $this->isFolder($folder . '/' . $entry, $folder)) {
                continue;
            }

            $inside = $this->list($folder . '/' . $entry);
            array_push($found, ...$this->inFolder($folder, $entry . '/', $inside, $base, $videos, count($videos) === 1));

            // "Subs/<video name>/2_English.srt"
            foreach ($inside as $child) {
                $path = $folder . '/' . $entry . '/' . $child;

                if (mb_strtolower($child) === $base && $this->isFolder($path, $folder)) {
                    foreach ($this->subtitleFiles($folder, $entry . '/' . $child . '/', $this->list($path)) as [$name, $relative, $format]) {
                        $found[] = $this->describe($relative, $format, SubtitleNameTags::parse($this->stem($name)));
                    }
                }
            }
        }

        usort($found, static fn (ExternalSubtitle $a, ExternalSubtitle $b): int => strcmp($a->relativePath, $b->relativePath));

        return $found;
    }

    /**
     * @param list<string> $entries
     * @param list<string> $videos       Lower-case base names of the videos in the video's folder.
     * @param bool         $takeTagNames Whether a name made of tags only ("English.srt") belongs to the video.
     *
     * @return list<ExternalSubtitle>
     */
    private function inFolder(string $root, string $prefix, array $entries, string $base, array $videos, bool $takeTagNames): array
    {
        $found = [];

        foreach ($this->subtitleFiles($root, $prefix, $entries) as [$name, $relative, $format]) {
            $stem  = $this->stem($name);
            $owner = $this->owner($stem, $videos);

            if ($owner === $base) {
                $suffix = mb_substr($stem, mb_strlen($base));
                $tags   = SubtitleNameTags::parse($suffix);

                if (trim($suffix, implode('', self::SEPARATORS) . '])') === '' || $tags->endsInTags) {
                    $found[] = $this->describe($relative, $format, $tags);
                }
            } elseif ($owner === null && $takeTagNames) {
                $tags = SubtitleNameTags::parse($stem);

                if ($tags->onlyTags) {
                    $found[] = $this->describe($relative, $format, $tags);
                }
            }
        }

        return $found;
    }

    /**
     * The video with the longest name that the subtitle name starts with.
     *
     * @param list<string> $videos
     */
    private function owner(string $stem, array $videos): ?string
    {
        $stem  = mb_strtolower($stem);
        $owner = null;

        foreach ($videos as $video) {
            $matches = $stem === $video
                || (str_starts_with($stem, $video) && in_array(substr($stem, strlen($video), 1), self::SEPARATORS, true));

            if ($matches && ($owner === null || strlen($video) > strlen($owner))) {
                $owner = $video;
            }
        }

        return $owner;
    }

    /**
     * @param list<string> $entries
     *
     * @return list<array{string, string, SubtitleFormat}> Name, path relative to the video's folder, format.
     */
    private function subtitleFiles(string $root, string $prefix, array $entries): array
    {
        $byName = [];

        foreach ($entries as $entry) {
            $byName[mb_strtolower($entry)] = true;
        }

        $files = [];

        foreach ($entries as $entry) {
            $format = match ($this->extension($entry)) {
                'srt'   => SubtitleFormat::Srt,
                'vtt'   => SubtitleFormat::Vtt,
                'ass'   => SubtitleFormat::Ass,
                'ssa'   => SubtitleFormat::Ssa,
                'sup'   => SubtitleFormat::Pgs,
                // VobSub is an index plus data; a lone .sub is some other, unsupported format.
                'idx'   => isset($byName[mb_strtolower($this->stem($entry)) . '.sub']) ? SubtitleFormat::VobSub : null,
                default => null,
            };
            $path = $root . '/' . $prefix . $entry;

            if ($format !== null && is_file($path) && $this->staysInside($path, $root)) {
                $files[] = [$entry, $prefix . $entry, $format];
            }
        }

        return $files;
    }

    private function describe(string $relativePath, SubtitleFormat $format, SubtitleNameTags $tags): ExternalSubtitle
    {
        return new ExternalSubtitle($relativePath, $format, $tags->language, $tags->isForced, $tags->isSdh);
    }

    private function isFolder(string $path, string $root): bool
    {
        return is_dir($path) && $this->staysInside($path, $root);
    }

    /** A symbolic link may not lead out of the video's folder. */
    private function staysInside(string $path, string $root): bool
    {
        $real     = realpath($path);
        $realRoot = realpath($root);

        return $real !== false && $realRoot !== false
            && str_starts_with(str_replace('\\', '/', $real), rtrim(str_replace('\\', '/', $realRoot), '/') . '/');
    }

    /**
     * @return list<string> Entry names, hidden ones left out.
     */
    private function list(string $folder): array
    {
        $entries = is_dir($folder) && is_readable($folder) ? scandir($folder === '' ? '/' : $folder) : false;

        if ($entries === false) {
            throw new SubtitleDiscoveryException('A folder could not be listed: ' . basename($folder));
        }

        return array_values(array_filter($entries, static fn (string $name): bool => ! str_starts_with($name, '.')));
    }

    // pathinfo() depends on the locale and mangles non-ASCII names.
    private function stem(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? $name : substr($name, 0, $dot);
    }

    private function extension(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }
}
