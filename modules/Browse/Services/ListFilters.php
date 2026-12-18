<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\StreamFilter;

/**
 * What the address of a list asks for. Anything unusable is as if not given.
 */
final readonly class ListFilters
{
    public const VIEWS = ['grid', 'list'];

    private const MAX_TEXT = 100;

    public function __construct(
        public string $text = '',
        public ?WatchState $state = null,
        public ?int $libraryId = null,
        public ?int $year = null,
        public ?int $genreId = null,
        public BrowseSort $sort = BrowseSort::Name,
        public bool $reverse = false,
        public ?string $view = null,
        public int $page = 1,
        public StreamFilter $streams = new StreamFilter(),
        /** The language a title was made in (ISO 639-1), as TMDB says. */
        public ?string $language = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $text   = static fn (string $name): string => is_string($query[$name] ?? null) ? $query[$name] : '';
        $number = static fn (string $name): ?int => preg_match('/^[1-9]\d{0,17}$/D', $text($name)) === 1 ? (int) $text($name) : null;

        $language = static fn (string $name): ?string => preg_match('/^[a-z]{2,3}$/D', $text($name)) === 1 ? $text($name) : null;

        return new self(
            trim(mb_substr(str_replace("\0", '', mb_scrub($text('q'), 'UTF-8')), 0, self::MAX_TEXT)),
            WatchState::tryFrom($text('state')),
            $number('library'),
            preg_match('/^(18|19|20|21)\d\d$/D', $text('year')) === 1 ? (int) $text('year') : null,
            $number('genre'),
            BrowseSort::tryFrom($text('sort')) ?? BrowseSort::Name,
            $text('reverse') === '1',
            in_array($text('view'), self::VIEWS, true) ? $text('view') : null,
            min(1_000_000, $number('page') ?? 1),
            new StreamFilter(
                array_key_exists($text('resolution'), StreamFilter::RESOLUTIONS) ? $text('resolution') : null,
                $language('audio_lang'),
                $language('sub_lang'),
            ),
            $language('language'),
        );
    }

    /** Whether nothing narrows or reorders the list. */
    public function isPlain(): bool
    {
        return $this->query() === [];
    }

    /** Whether one of the choices behind "Filters and sorting" is made. */
    public function hasExtras(): bool
    {
        return $this->libraryId !== null || $this->year !== null || $this->genreId !== null || $this->language !== null
            || ! $this->streams->isEmpty() || $this->sort !== BrowseSort::Name || $this->reverse;
    }

    /**
     * The address parameters of these filters, without view and page.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'q'       => $this->text,
            'state'   => $this->state->value ?? '',
            'library' => (string) $this->libraryId,
            'year'    => (string) $this->year,
            'genre'   => (string) $this->genreId,
            'language' => (string) $this->language,
            'resolution' => (string) $this->streams->resolution,
            'audio_lang' => (string) $this->streams->audioLanguage,
            'sub_lang'   => (string) $this->streams->subtitleLanguage,
            'sort'    => $this->sort === BrowseSort::Name ? '' : $this->sort->value,
            'reverse' => $this->reverse ? '1' : '',
        ], static fn (string $value): bool => $value !== '');
    }
}
