<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A movie or show waiting for metadata, with the identity it had when it was read.
 */
final readonly class MetadataTarget
{
    /**
     * @param string   $name    As recognized from the file name.
     * @param int|null $tmdbId  Set already when the record is known.
     * @param bool        $refresh The title is matched, and what it holds is getting old.
     * @param string|null $imdbId    An IMDb id ("tt0133093") from an NFO file of its files, else written in
     *                               the path of one of them.
     * @param int|null    $nfoTmdbId A TMDB number an NFO file of its files gives (REC-08).
     * @param int|null    $tvdbId    Shows: a TVDB number their tvshow.nfo gives.
     */
    public function __construct(
        public int $id,
        public TitleKind $kind,
        public int $libraryId,
        public string $name,
        public string $matchKey,
        public ?int $year,
        public ?int $tmdbId,
        public bool $matchLocked,
        public bool $refresh = false,
        public ?string $imdbId = null,
        public ?int $nfoTmdbId = null,
        public ?int $tvdbId = null,
    ) {
    }
}
