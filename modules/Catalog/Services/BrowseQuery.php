<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Which movies and shows of the visible libraries to list. What the catalog does
 * not know itself (watch state, genres) arrives as lists of title ids.
 */
final readonly class BrowseQuery
{
    /**
     * @param list<TitleKind>    $kinds      movies, shows or both
     * @param bool               $enabledOnly leave out libraries that nothing plays from
     * @param string             $text       part of a name, typos and accents forgiven
     * @param list<int>|null     $onlyIds    null for no restriction; an empty list matches nothing
     * @param list<int>          $exceptIds
     * @param list<int>|null     $genreIds   like $onlyIds, for what a metadata source said: titles
     *                                       whose metadata is not current do not count
     * @param array<int, string> $ranks      time by title id, for BrowseSort::Ranked; others last
     * @param StreamFilter       $streams    what a file of the movie, or of an episode, must hold
     */
    public function __construct(
        public array $kinds,
        public ?int $libraryId = null,
        public bool $enabledOnly = false,
        public ?int $year = null,
        public string $text = '',
        public ?array $onlyIds = null,
        public array $exceptIds = [],
        public ?array $genreIds = null,
        public BrowseSort $sort = BrowseSort::Name,
        public bool $reverse = false,
        public array $ranks = [],
        public StreamFilter $streams = new StreamFilter(),
    ) {
    }
}
