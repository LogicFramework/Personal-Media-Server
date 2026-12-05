<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Review;

use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\Title;
use Modules\Metadata\Repositories\MetadataRepository;

/**
 * What was not certain enough to apply (REC-05). It trusts its caller: choosing
 * a record is for administrators.
 */
class ReviewQueue
{
    public function __construct(
        private readonly CatalogMetadata $catalog,
        private readonly MetadataRepository $metadata,
    ) {
    }

    public function count(): int
    {
        return $this->catalog->reviewCount();
    }

    /**
     * @return list<ReviewItem> by name
     */
    public function items(int $limit = 50, int $offset = 0): array
    {
        $titles  = $this->catalog->reviewQueue($limit, $offset);
        $matches = $this->metadata->matches(array_map(static fn (Title $t): int => $t->id, $titles));

        return array_map(static fn (Title $title): ReviewItem => new ReviewItem(
            $title,
            $matches[$title->id]['reason'] ?? null,
            $matches[$title->id]['candidates'] ?? [],
        ), $titles);
    }
}
