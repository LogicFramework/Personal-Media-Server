<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

use Closure;
use Modules\Sources\Artwork\PosterStore;
use Throwable;

/**
 * Looks a followed show up on TMDB so it can be listed like the shows of the library: its
 * picture, summary and year. The first result for the name is taken; the name on a site is
 * often a transliteration, so a miss is normal and is remembered, not retried every time.
 */
final class ShowLookup
{
    /**
     * @param Closure(string): ?array{id: int, name: string, year: ?int, overview: ?string, poster_url: ?string} $search
     * @param Closure(string): string                                                                              $download bytes of a picture address
     */
    public function __construct(
        private readonly TrackingRepository $repository,
        private readonly Closure $search,
        private readonly Closure $download,
        private readonly ?PosterStore $posters,
    ) {
    }

    /** The followed shows not looked up yet. */
    public function pending(): array
    {
        return $this->repository->unlookedSeries();
    }

    public function lookup(int $seriesId): void
    {
        $series = $this->repository->find($seriesId);

        if ($series === null || $series['tmdb_checked_at'] !== null) {
            return;
        }

        try {
            $found = ($this->search)((string) $series['name']);
        } catch (Throwable) {
            return; // Not recorded: it is tried again later.
        }

        $poster = null;

        if ($found !== null && $found['poster_url'] !== null && $this->posters !== null) {
            try {
                $poster = $this->posters->write($seriesId, ($this->download)($found['poster_url']));
            } catch (Throwable) {
                $poster = null;
            }
        }

        $this->repository->saveLookup($seriesId, $found['id'] ?? null, $poster, $found['overview'] ?? null, $found['year'] ?? null);
    }
}
