<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use DateTimeImmutable;

/**
 * One movie or episode another server reports a person played or started (ADM-10).
 */
final readonly class SourceItem
{
    /**
     * @param 'movie'|'episode'                                   $kind
     * @param array{tmdb?: int, imdb?: string, tvdb?: int}        $ids     of the movie, or of the episode's show
     * @param string                                              $name    the movie's name, or the show's
     * @param int|null                                            $season  episodes only
     * @param int|null                                            $episode episodes only
     * @param int|null                                            $lastEpisode the last episode of a file holding several
     */
    public function __construct(
        public string $kind,
        public string $name,
        public ?int $year,
        public array $ids,
        public bool $played,
        public int $positionMs,
        public ?int $durationMs,
        public ?DateTimeImmutable $lastPlayedAt,
        public int $playCount,
        public ?int $season = null,
        public ?int $episode = null,
        public ?int $lastEpisode = null,
    ) {
    }

    /** How the item is named in the list of what was not found: titles only. */
    public function label(): string
    {
        if ($this->kind === 'movie') {
            return $this->name . ($this->year === null ? '' : ' (' . $this->year . ')');
        }

        return sprintf('%s S%02dE%02d', $this->name, (int) $this->season, (int) $this->episode);
    }

    /**
     * Record numbers as the other servers write them: "tt0133093" for IMDb, digits for TMDB and TVDB.
     *
     * @param array<string, mixed> $raw by provider name, any case
     *
     * @return array{tmdb?: int, imdb?: string, tvdb?: int}
     */
    public static function ids(array $raw): array
    {
        $ids = [];

        foreach ($raw as $provider => $value) {
            $value = trim((string) (is_scalar($value) ? $value : ''));

            match (strtolower((string) $provider)) {
                'tmdb'  => preg_match('/^[1-9]\d{0,9}$/D', $value) === 1 ? $ids['tmdb'] = (int) $value : null,
                'tvdb'  => preg_match('/^[1-9]\d{0,9}$/D', $value) === 1 ? $ids['tvdb'] = (int) $value : null,
                'imdb'  => preg_match('/^tt\d{5,12}$/D', $value) === 1 ? $ids['imdb'] = $value : null,
                default => null,
            };
        }

        return $ids;
    }
}
