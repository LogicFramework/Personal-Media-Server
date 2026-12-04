<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Services\MetadataProvider;

/**
 * Searches the provider and scores what it returns. Writes nothing.
 */
class TitleMatcher
{
    public function __construct(
        private readonly MetadataProvider $provider,
        private readonly MatchScorer $scorer,
    ) {
    }

    /**
     * A provider failure is not a "no match": it propagates so that the caller
     * retries later instead of filing the title for review.
     *
     * @throws MetadataException
     */
    public function match(MatchQuery $query): MatchResult
    {
        $results = $this->search($query, $query->year);
        $match   = $this->scorer->evaluate($query, $results);

        if ($query->year === null || $match->status === MatchStatus::Matched) {
            return $match;
        }

        // The year filter is exact, so a year that is slightly wrong hides the title.
        $known = array_column($results, 'id');

        foreach ($this->search($query, null) as $result) {
            if (! in_array($result->id, $known, true)) {
                $results[] = $result;
            }
        }

        return $this->scorer->evaluate($query, $results);
    }

    /**
     * @return list<SearchResult>
     */
    private function search(MatchQuery $query, ?int $year): array
    {
        return $query->kind === TitleKind::Movie
            ? $this->provider->searchMovies($query->title, $year)
            : $this->provider->searchShows($query->title, $year);
    }
}
