<?php

declare(strict_types=1);

namespace Modules\Subtitles\Services;

use Modules\Subtitles\Providers\ProviderFile;
use Modules\Subtitles\Providers\SubtitleProviderException;

/**
 * Keeps downloaded subtitle files in the application's own storage
 * (`Config\Pms::subtitleStore()`), named by the hash of their content. It
 * refuses a folder that overlaps a media root: nothing is ever written there.
 * Content is stored as received (it is untrusted text and is never executed);
 * the converter in `Playback` decodes and cleans it into WebVTT.
 */
class SubtitleStore
{
    /** Extensions the converter reads. */
    private const FORMATS = ['srt', 'vtt', 'ass', 'ssa'];

    /**
     * @param list<string> $mediaRoots
     */
    public function __construct(
        private readonly string $directory,
        private readonly array $mediaRoots,
        private readonly int $maxBytes,
    ) {
    }

    /**
     * @return array{path: string, format: string} the path below the store, and the subtitle format
     *
     * @throws SubtitleProviderException
     */
    public function keep(ProviderFile $file): array
    {
        $format = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));

        if (! in_array($format, self::FORMATS, true)) {
            throw new SubtitleProviderException(SubtitleProviderException::NO_FILE, 'Not a supported subtitle format.');
        }

        $size = strlen($file->content);

        if ($size === 0 || $size > $this->maxBytes || str_contains(substr($file->content, 0, 4096), "\0") && ! $this->looksLikeUtf16($file->content)) {
            throw new SubtitleProviderException(SubtitleProviderException::INVALID, 'The subtitle is empty, too large or not text.');
        }

        $hash     = hash('sha256', $file->content);
        $relative = substr($hash, 0, 2) . '/' . $hash . '.' . $format;
        $target   = $this->directory . '/' . $relative;

        $this->assertOutsideMedia();

        if (is_file($target)) {
            return ['path' => $relative, 'format' => $format];
        }

        $folder = dirname($target);

        if (! is_dir($folder) && ! @mkdir($folder, 0750, true) && ! is_dir($folder)) {
            throw new SubtitleProviderException(SubtitleProviderException::UNAVAILABLE, 'Could not create the subtitle folder.');
        }

        // Atomic: the converter never sees a partial file.
        $temporary = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (file_put_contents($temporary, $file->content) !== $size || ! rename($temporary, $target)) {
            @unlink($temporary);

            throw new SubtitleProviderException(SubtitleProviderException::UNAVAILABLE, 'Could not store the subtitle. Is the disk full?');
        }

        return ['path' => $relative, 'format' => $format];
    }

    /** Removes a stored file that no row names any more. */
    public function discard(string $relativePath): void
    {
        if (preg_match('#^[0-9a-f]{2}/[0-9a-f]{64}\.(srt|vtt|ass|ssa)$#D', $relativePath) === 1) {
            @unlink($this->directory . '/' . $relativePath);
        }
    }

    /** UTF-16 text has NUL bytes, and is a byte order mark away from being recognized. */
    private function looksLikeUtf16(string $content): bool
    {
        return str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF");
    }

    private function assertOutsideMedia(): void
    {
        $store = $this->resolve($this->directory);

        foreach ($this->mediaRoots as $root) {
            $root = $this->resolve($root);

            if (str_starts_with($store . '/', rtrim($root, '/') . '/') || str_starts_with($root . '/', $store . '/')) {
                throw new SubtitleProviderException(SubtitleProviderException::UNAVAILABLE, 'The subtitle folder overlaps a media folder.');
            }
        }
    }

    /** realpath() for a path whose last folders may not exist yet. */
    private function resolve(string $path): string
    {
        $missing = [];

        while (($real = realpath($path)) === false) {
            array_unshift($missing, basename($path));
            $parent = dirname($path);

            if ($parent === $path) {
                break;
            }

            $path = $parent;
        }

        return rtrim(implode('/', [rtrim((string) $real, '/'), ...$missing]), '/');
    }
}
