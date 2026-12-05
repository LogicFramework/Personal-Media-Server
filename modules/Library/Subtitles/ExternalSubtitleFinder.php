<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

use Modules\Library\Support\VideoFiles;

/**
 * Finds the subtitle files that belong to a video: same base name in the same
 * folder, or in a "Subs" folder (docs/STREAMING.md section 7). Only lists
 * directories; no file is opened or changed.
 */
final class ExternalSubtitleFinder
{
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

        $name = substr($videoPath, $slash + 1);

        return $this->findForVideos(substr($videoPath, 0, $slash), [$name])[$name];
    }

    /**
     * The same for several videos of one folder, listing each directory only once.
     *
     * @param string       $folder     Absolute path of the folder.
     * @param list<string> $videoNames File names of videos in it.
     *
     * @return array<string, list<ExternalSubtitle>> By video file name, each ordered by path.
     *
     * @throws SubtitleDiscoveryException when a folder cannot be listed.
     */
    public function findForVideos(string $folder, array $videoNames): array
    {
        $bases = [];

        foreach ($videoNames as $name) {
            $bases[$name] = mb_strtolower($this->stem($name));
        }

        $found  = $this->findByBaseName(str_replace('\\', '/', $folder), array_values($bases));
        $result = [];

        foreach ($bases as $name => $base) {
            $result[$name] = $found[$base];
        }

        return $result;
    }

    /**
     * @param list<string> $bases Lower-case base names of the wanted videos.
     *
     * @return array<string, list<ExternalSubtitle>> By base name.
     */
    private function findByBaseName(string $folder, array $bases): array
    {
        $entries = $this->list($folder);

        // Every video next to these competes for the subtitles: "Film 2.srt" is not "Film"'s.
        $videos = array_fill_keys($bases, true);

        foreach ($entries as $entry) {
            if (VideoFiles::isVideo($entry) && is_file($folder . '/' . $entry)) {
                $videos[mb_strtolower($this->stem($entry))] = true;
            }
        }

        $found = array_fill_keys($bases, []);
        // A name made of tags only ("English.srt") belongs to a video that has the folder to itself.
        $only = count($videos) === 1 ? (string) array_key_first($videos) : null;

        $this->assign($found, $videos, $this->subtitleFiles($folder, '', $entries), null);

        foreach ($entries as $entry) {
            if (! in_array(mb_strtolower($entry), self::SUBTITLE_FOLDERS, true) || ! $this->isFolder($folder . '/' . $entry, $folder)) {
                continue;
            }

            $inside = $this->list($folder . '/' . $entry);
            $this->assign($found, $videos, $this->subtitleFiles($folder, $entry . '/', $inside), $only);

            // "Subs/<video name>/2_English.srt"
            foreach ($inside as $child) {
                $base = mb_strtolower($child);
                $path = $folder . '/' . $entry . '/' . $child;

                if (isset($found[$base]) && $this->isFolder($path, $folder)) {
                    foreach ($this->subtitleFiles($folder, $entry . '/' . $child . '/', $this->list($path)) as [$name, $relative, $format]) {
                        $found[$base][] = $this->describe($relative, $format, SubtitleNameTags::parse($this->stem($name)));
                    }
                }
            }
        }

        foreach ($found as $base => $subtitles) {
            usort($subtitles, static fn (ExternalSubtitle $a, ExternalSubtitle $b): int => strcmp($a->relativePath, $b->relativePath));
            $found[$base] = $subtitles;
        }

        return $found;
    }

    /**
     * Gives each subtitle file to the video it belongs to, if that one is wanted.
     *
     * @param array<string, list<ExternalSubtitle>>       $found        Wanted videos by base name.
     * @param array<string, true>                         $videos       Base names of all videos in the folder.
     * @param list<array{string, string, SubtitleFormat}> $files
     * @param string|null                                 $tagNameOwner Video that gets names made of tags only.
     */
    private function assign(array &$found, array $videos, array $files, ?string $tagNameOwner): void
    {
        foreach ($files as [$name, $relative, $format]) {
            $stem  = $this->stem($name);
            $owner = $this->owner($stem, $videos);

            if ($owner !== null) {
                if (! isset($found[$owner])) {
                    continue;
                }

                $suffix = mb_substr($stem, mb_strlen($owner));
                $tags   = SubtitleNameTags::parse($suffix);

                if (trim($suffix, implode('', self::SEPARATORS) . '])') === '' || $tags->endsInTags) {
                    $found[$owner][] = $this->describe($relative, $format, $tags);
                }
            } elseif ($tagNameOwner !== null && isset($found[$tagNameOwner])) {
                $tags = SubtitleNameTags::parse($stem);

                if ($tags->onlyTags) {
                    $found[$tagNameOwner][] = $this->describe($relative, $format, $tags);
                }
            }
        }
    }

    /**
     * The video with the longest name that the subtitle name starts with.
     *
     * @param array<string, true> $videos
     */
    private function owner(string $stem, array $videos): ?string
    {
        $stem = mb_strtolower($stem);

        if (isset($videos[$stem])) {
            return $stem;
        }

        // Every prefix that ends before a separator, longest first.
        for ($end = strlen($stem) - 1; $end > 0; $end--) {
            if (in_array($stem[$end], self::SEPARATORS, true) && isset($videos[substr($stem, 0, $end)])) {
                return substr($stem, 0, $end);
            }
        }

        return null;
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
