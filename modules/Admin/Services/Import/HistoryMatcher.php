<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Metadata\Services\TitleFacts;

/**
 * Finds the movies and episodes of this catalog another server's items are (ADM-10), by the record
 * numbers already stored here: TMDB first, then IMDb, then TVDB; an episode by its show and its
 * season and episode numbers. Nothing is guessed from names and TMDB is not asked. Which of the
 * titles an account may see is decided later, by Activity through the catalog.
 */
final class HistoryMatcher
{
    /** @var array<string, list<int>>|null movies and shows by "kind:provider:number" */
    private ?array $index = null;

    /** @var array<int, array<string, int>> episode ids of a show by "season:episode" */
    private array $episodes = [];

    public function __construct(
        private readonly CatalogMetadata $records,
        private readonly TitleFacts $facts,
        private readonly Catalog $catalog,
    ) {
    }

    /**
     * @return list<int> the movies, or episodes, the item is here; empty when none is found
     */
    public function match(SourceItem $item): array
    {
        $tops = $this->tops($item->kind === 'movie' ? TitleKind::Movie : TitleKind::Show, $item->ids);

        if ($item->kind === 'movie' || $tops === []) {
            return $tops;
        }

        $found = [];

        foreach ($tops as $showId) {
            $episodes = $this->episodesOf($showId);

            for ($number = (int) $item->episode; $number <= max((int) $item->episode, (int) $item->lastEpisode); $number++) {
                if (isset($episodes[$item->season . ':' . $number])) {
                    $found[] = $episodes[$item->season . ':' . $number];
                }
            }
        }

        return $found;
    }

    /**
     * @param array{tmdb?: int, imdb?: string, tvdb?: int} $ids
     *
     * @return list<int>
     */
    private function tops(TitleKind $kind, array $ids): array
    {
        $index = $this->index ??= $this->build();

        foreach (['tmdb', 'imdb', 'tvdb'] as $provider) {
            if (isset($ids[$provider], $index[$kind->value . ':' . $provider . ':' . $ids[$provider]])) {
                return $index[$kind->value . ':' . $provider . ':' . $ids[$provider]];
            }
        }

        return [];
    }

    /** @return array<string, list<int>> */
    private function build(): array
    {
        $imdb  = $this->facts->imdbIds();
        $index = [];

        foreach ($this->records->recordIds() as $title) {
            $keys = [
                'tmdb' => $title['tmdb'],
                'imdb' => $imdb[$title['id']] ?? $title['imdb'],
                'tvdb' => $title['kind'] === TitleKind::Show ? $title['tvdb'] : null,
            ];

            foreach ($keys as $provider => $value) {
                if ($value !== null) {
                    $index[$title['kind']->value . ':' . $provider . ':' . $value][] = $title['id'];
                }
            }
        }

        return $index;
    }

    /** @return array<string, int> */
    private function episodesOf(int $showId): array
    {
        if (! isset($this->episodes[$showId])) {
            $this->episodes[$showId] = [];

            foreach ($this->catalog->episodesOf([$showId])[$showId] ?? [] as $episode) {
                /** @var Title $episode */
                $this->episodes[$showId][$episode->seasonNumber . ':' . $episode->episodeNumber] = $episode->id;
            }
        }

        return $this->episodes[$showId];
    }
}
