<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\SearchResult;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Services\MetadataProvider;

/**
 * Searches the provider and scores what it returns. Writes nothing.
 */
class TitleMatcher
{
    /** Candidates whose other names are asked for: one request each. */
    private const ASKED_FOR_NAMES = 3;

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

        if ($match->status === MatchStatus::Matched) {
            return $match;
        }

        if ($query->year === null) {
            return $this->byOtherNames($query, $match);
        }

        // The year filter is exact, so a year that is slightly wrong hides the title.
        $known = array_column($results, 'id');

        foreach ($this->search($query, null) as $result) {
            if (! in_array($result->id, $known, true)) {
                $results[] = $result;
            }
        }

        return $this->byOtherNames($query, $this->scorer->evaluate($query, $results));
    }

    /**
     * A file is often named as the title is called somewhere else (the Turkish name of a show
     * listed in English). The search finds it by that name, but the result carries only two
     * names, so the best candidates are asked for all of theirs and scored again.
     *
     * @throws MetadataException
     */
    private function byOtherNames(MatchQuery $query, MatchResult $match): MatchResult
    {
        if ($match->status === MatchStatus::Matched || $match->candidates === []) {
            return $match;
        }

        $results = array_map(static fn (ScoredCandidate $c): SearchResult => $c->result, $match->candidates);

        foreach (array_slice($results, 0, self::ASKED_FOR_NAMES, true) as $index => $result) {
            try {
                $results[$index] = $result->knownAs($this->provider->names($result->kind, $result->id));
            } catch (NotFoundException | InvalidResponseException) {
                // Scored by the two names it has.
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
