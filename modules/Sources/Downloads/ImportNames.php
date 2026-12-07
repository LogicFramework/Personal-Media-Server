<?php

declare(strict_types=1);

namespace Modules\Sources\Downloads;

/**
 * The name an imported file gets, built from the item's own fields and the sniffed type; no
 * part of an address, a header or a page is ever used as a path. The layout is the one the
 * library scan recognises: `Show/Season 01/Show - S01E02.mkv`, `Movie/Movie.mp4`.
 */
final class ImportNames
{
    public static function clean(string $text): string
    {
        $text = preg_replace('/[^\p{L}\p{N} ._()\-]+/u', ' ', $text) ?? '';
        $text = trim((string) preg_replace('/\s+/u', ' ', $text), " .-\t");

        return mb_substr($text === '' ? 'item' : $text, 0, 100);
    }

    /**
     * @return array{folder: string, base: string} folder relative to the import root (no leading slash) and the file name without extension
     */
    public static function of(string $kind, string $name, ?int $season, ?int $episode): array
    {
        $name = self::clean($name);

        if ($kind === 'episode' && $season !== null && $episode !== null) {
            return ['folder' => sprintf('%s/Season %02d', $name, $season), 'base' => sprintf('%s - S%02dE%02d', $name, $season, $episode)];
        }

        return ['folder' => $name, 'base' => $name];
    }
}
