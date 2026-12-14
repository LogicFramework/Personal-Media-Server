<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Review;

use Modules\Catalog\Services\Title;

/**
 * A movie or show waiting for a person to choose its TMDB record.
 */
final readonly class ReviewItem
{
    /**
     * @param string|null                $reason     a ReviewReason value; null when nothing was found
     * @param list<array<string, mixed>> $candidates best first: tmdb_id, name, original_name, year,
     *                                               release_date, popularity,
     *                                               overview, poster_path, score, title_similarity
     */
    public function __construct(
        public Title $title,
        public ?string $reason,
        public array $candidates,
    ) {
    }
}
