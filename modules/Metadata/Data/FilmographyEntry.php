<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/** One movie or show a person is credited in, as TMDB lists it: on this server or not. */
final readonly class FilmographyEntry
{
    /**
     * @param TitleKind   $kind       a movie or a show
     * @param string|null $character  the roles played, for an actor
     * @param string|null $posterPath the cover TMDB names
     * @param int|null    $episodes   in how many episodes of a show, where TMDB says
     */
    public function __construct(
        public TitleKind $kind,
        public int $tmdbId,
        public string $name,
        public ?int $year,
        public CreditRole $role,
        public ?string $character,
        public ?string $posterPath,
        public ?int $episodes,
    ) {
    }

    /**
     * @return array{kind: string, id: int, name: string, year: int|null, role: string, character: string|null, poster: string|null, episodes: int|null}
     */
    public function toArray(): array
    {
        return [
            'kind'      => $this->kind->value,
            'id'        => $this->tmdbId,
            'name'      => $this->name,
            'year'      => $this->year,
            'role'      => $this->role->value,
            'character' => $this->character,
            'poster'    => $this->posterPath,
            'episodes'  => $this->episodes,
        ];
    }
}
