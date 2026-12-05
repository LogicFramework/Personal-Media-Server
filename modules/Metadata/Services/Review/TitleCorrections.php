<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Review;

use Closure;
use Modules\Catalog\Services\CatalogCorrection;
use Modules\Catalog\Services\CorrectionException;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind as CatalogKind;
use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\Artwork\ArtworkStore;
use Modules\Metadata\Services\MetadataProvider;

/**
 * An administrator's decisions about records (REC-06): the catalog notes the
 * decision, and what was stored about the title before goes with it.
 */
class TitleCorrections
{
    private const RESULTS = 20;

    /**
     * @param MetadataProvider  $search set up to give up quickly: a person waits
     * @param ArtworkStore|null $store  null without a cache directory
     */
    public function __construct(
        private readonly CatalogCorrection $catalog,
        private readonly MetadataProvider $search,
        private readonly MetadataRepository $metadata,
        private readonly ImageRepository $images,
        private readonly ?ArtworkStore $store,
    ) {
    }

    /**
     * @return list<SearchResult>
     *
     * @throws MetadataException
     */
    public function search(Title $title, string $query, ?int $year): array
    {
        $found = $title->kind === CatalogKind::Movie
            ? $this->search->searchMovies($query, $year)
            : $this->search->searchShows($query, $year);

        return array_slice($found, 0, self::RESULTS);
    }

    /**
     * @throws CorrectionException
     */
    public function choose(int $titleId, int $tmdbId): void
    {
        $this->dropping(fn (): array => $this->catalog->chooseRecord($titleId, $tmdbId));
    }

    /**
     * @throws CorrectionException
     */
    public function withoutRecord(int $titleId): void
    {
        $this->dropping(fn (): array => $this->catalog->withoutRecord($titleId));
    }

    /**
     * @throws CorrectionException
     */
    public function automatic(int $titleId): void
    {
        $this->dropping(fn (): array => $this->catalog->automatic($titleId));
    }

    /**
     * @throws CorrectionException
     */
    public function merge(int $fromId, int $intoId): void
    {
        $this->dropping(fn (): array => $this->catalog->merge($fromId, $intoId));
    }

    /**
     * @param Closure(): list<int> $decide returns the titles whose metadata no longer applies
     */
    private function dropping(Closure $decide): void
    {
        $files = $this->metadata->transaction(function () use ($decide): array {
            $titles = $decide();
            $this->metadata->removeOfTitles($titles);

            return $this->images->removeTmdbOfTitles($titles);
        });

        foreach ($files as $file) {
            $this->store?->delete($file);
        }
    }
}
