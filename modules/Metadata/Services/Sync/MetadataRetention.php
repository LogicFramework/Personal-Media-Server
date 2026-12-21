<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use Modules\Catalog\Services\CatalogMetadata;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\Artwork\ArtworkStore;
use Psr\Log\LoggerInterface;

/**
 * Keeps nothing from TMDB longer than its terms allow (MET-04). Needs no TMDB:
 * what could not be refreshed in time is deleted.
 */
class MetadataRetention
{
    /**
     * @param ArtworkStore|null $store null without a cache directory
     */
    public function __construct(
        private readonly CatalogMetadata $catalog,
        private readonly MetadataRepository $metadata,
        private readonly ImageRepository $images,
        private readonly ?ArtworkStore $store,
        private readonly LoggerInterface $logger,
        private readonly int $refreshAfterDays,
        private readonly int $expireAfterDays,
    ) {
    }

    public function purge(): void
    {
        $files = $this->metadata->transaction(function (): array {
            $titles = $this->catalog->expire($this->expireAfterDays);
            $this->metadata->removeOfTitles($titles);
            $files = [
                ...$this->images->removeTmdbOfTitles($titles),
                ...$this->images->expireTmdb($this->expireAfterDays),
            ];
            $this->catalog->lookUpAgain($this->metadata->removeFetchedBefore($this->expireAfterDays));
            $this->metadata->removeUnused();
            $this->metadata->removeCandidatesFetchedBefore($this->expireAfterDays);
            $collections = $this->catalog->staleCollections($this->expireAfterDays);
            $files       = [...$files, ...$this->images->removeOfCollections($collections)];
            $this->catalog->deleteCollections($collections);

            if ($titles !== []) {
                $this->logger->notice('Expired metadata of ' . count($titles) . ' titles was deleted.');
            }

            return $files;
        });

        // Only once the rows are gone for good.
        foreach ($files as $file) {
            $this->store?->delete($file);
        }
    }

    /** Puts old unsuccessful lookups back in line; they hold search results. */
    public function requeue(): void
    {
        $this->catalog->retryUnmatchedOlderThan($this->refreshAfterDays);
    }

    /** Whether anything waits for TMDB. */
    public function hasWork(): bool
    {
        return $this->catalog->hasPending($this->refreshAfterDays);
    }
}
