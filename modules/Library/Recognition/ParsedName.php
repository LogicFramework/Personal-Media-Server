<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * What a file name says about a media file.
 */
final readonly class ParsedName
{
    /**
     * @param string|null          $title    Movie title, or show title for an episode.
     * @param int|null             $season   Episodes only. 0 means specials.
     * @param list<int>            $episodes Episodes only, ascending. More than one for multi-episode files.
     * @param int|null             $part     Position of a file within a title split over several files.
     * @param list<ParseIssue>     $issues
     * @param array<string, mixed> $raw      GuessIt result, for the media_files.parsed column.
     */
    public function __construct(
        public ParsedKind $kind,
        public ?string $title = null,
        public ?string $alternativeTitle = null,
        public ?int $year = null,
        public ?int $season = null,
        public array $episodes = [],
        public ?string $episodeTitle = null,
        public ?int $part = null,
        public ?string $edition = null,
        public ?string $screenSize = null,
        public array $issues = [],
        public array $raw = [],
    ) {
    }

    public function isSpecial(): bool
    {
        return $this->season === 0;
    }
}
