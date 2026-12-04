<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * What the folders of a TV file say: "Show (2019)/Season 2/file" or "Show/Specials/file".
 */
final readonly class FolderContext
{
    private const SEASON_FOLDER  = '/^(?:season|saison|staffel|temporada|stagione|seizoen|series|s)[ ._-]*(\d{1,2})$/iu';
    private const SPECIAL_FOLDER = '/^specials?$/i';

    public function __construct(
        public ?string $showTitle = null,
        public ?int $showYear = null,
        public ?int $season = null,
    ) {
    }

    public static function fromPath(string $relativePath): self
    {
        $folders = array_slice(explode('/', $relativePath), 0, -1);

        for ($i = count($folders) - 1; $i >= 0; $i--) {
            if (preg_match(self::SEASON_FOLDER, trim($folders[$i]), $match) === 1) {
                $season = (int) $match[1];
            } elseif (preg_match(self::SPECIAL_FOLDER, trim($folders[$i])) === 1) {
                $season = 0;
            } else {
                continue;
            }

            [$title, $year] = $i > 0 ? self::readShowFolder($folders[$i - 1]) : [null, null];

            return new self($title, $year, $season);
        }

        return new self();
    }

    /**
     * @return array{string|null, int|null}
     */
    private static function readShowFolder(string $name): array
    {
        // Tags such as [tvdbid-1] or {edition-x}.
        $name = trim((string) preg_replace('/\[[^\]]*\]|\{[^}]*\}/', ' ', $name));
        $year = null;

        if (preg_match('/^(.+?)[ ._]*\(((?:19|20)\d{2})\)$/', $name, $match) === 1) {
            $name = $match[1];
            $year = (int) $match[2];
        }

        if (! str_contains($name, ' ')) {
            $name = str_replace(['.', '_'], ' ', $name);
        }

        $name = trim((string) preg_replace('/\s+/', ' ', $name));

        return [$name === '' ? null : $name, $year];
    }
}
