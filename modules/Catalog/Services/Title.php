<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A row of the titles table.
 */
final readonly class Title
{
    /**
     * @param string   $name      Empty for a season, and for an episode whose name is not known.
     * @param int|null $ratingAge the minimum age of the content rating (PRO-05); null when unrated
     */
    public function __construct(
        public int $id,
        public TitleKind $kind,
        public ?int $parentId,
        public ?int $libraryId,
        public string $name,
        public ?int $year,
        public ?int $seasonNumber,
        public ?int $episodeNumber,
        public bool $matchLocked,
        public ?string $originalName = null,
        public ?string $releaseDate = null,
        public ?string $overview = null,
        public ?int $tmdbId = null,
        public MetadataState $metadataState = MetadataState::Pending,
        public ?float $rating = null,
        public ?int $runtimeMs = null,
        public ?string $contentRating = null,
        public ?int $ratingAge = null,
    ) {
    }

    /** The year shown and filtered by: from the file name, otherwise from the release date. */
    public function releaseYear(): ?int
    {
        return $this->year ?? ($this->releaseDate === null ? null : (int) substr($this->releaseDate, 0, 4));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $number = static fn (string $column): ?int => $row[$column] === null ? null : (int) $row[$column];

        return new self(
            (int) $row['id'],
            TitleKind::from($row['kind']),
            $number('parent_id'),
            $number('library_id'),
            $row['name'],
            $number('year'),
            $number('season_number'),
            $number('episode_number'),
            in_array($row['match_locked'], [true, 't', '1', 1], true),
            $row['original_name'] ?? null,
            $row['release_date'] ?? null,
            $row['overview'] ?? null,
            $number('tmdb_id'),
            MetadataState::from($row['metadata_status'] ?? 'pending'),
            isset($row['rating']) ? (float) $row['rating'] : null,
            isset($row['runtime_ms']) ? (int) $row['runtime_ms'] : null,
            $row['content_rating'] ?? null,
            isset($row['rating_age']) ? (int) $row['rating_age'] : null,
        );
    }
}
