<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

/**
 * The episodes of one show in viewing order.
 */
final readonly class ShowEpisodes
{
    /** @var list<Episode> ordered by season and episode number, specials (season 0) first */
    public array $episodes;

    /** @param array<Episode> $episodes in any order */
    public function __construct(public int $showId, array $episodes)
    {
        usort($episodes, static fn (Episode $a, Episode $b): int => [$a->seasonNumber, $a->episodeNumber, $a->titleId]
            <=> [$b->seasonNumber, $b->episodeNumber, $b->titleId]);

        $this->episodes = $episodes;
    }

    /** @return list<Episode> */
    public function season(int $seasonNumber): array
    {
        return array_values(array_filter(
            $this->episodes,
            static fn (Episode $episode): bool => $episode->seasonNumber === $seasonNumber,
        ));
    }

    /**
     * Title ids a manual mark applies to: one season, or the whole show including specials.
     *
     * @return list<int>
     */
    public function titleIds(?int $seasonNumber = null): array
    {
        $episodes = $seasonNumber === null ? $this->episodes : $this->season($seasonNumber);

        return array_map(static fn (Episode $episode): int => $episode->titleId, $episodes);
    }

    /**
     * Episodes after the given one in the same sequence. Specials and regular
     * episodes are separate sequences, so neither leads into the other.
     *
     * @return list<Episode> empty when the title is last or not part of this show
     */
    public function following(int $titleId): array
    {
        $current = null;
        $following = [];

        foreach ($this->episodes as $episode) {
            if ($current === null) {
                if ($episode->titleId === $titleId) {
                    $current = $episode;
                }
            } elseif ($episode->isSpecial() === $current->isSpecial()) {
                $following[] = $episode;
            }
        }

        return $following;
    }

    /**
     * Episodes before the given one in the same sequence, the nearest first.
     *
     * @return list<Episode> empty when the title is first or not part of this show
     */
    public function preceding(int $titleId): array
    {
        $current = null;

        foreach ($this->episodes as $episode) {
            if ($episode->titleId === $titleId) {
                $current = $episode;

                break;
            }
        }

        if ($current === null) {
            return [];
        }

        $before = [];

        foreach ($this->episodes as $episode) {
            if ($episode === $current) {
                break;
            }

            if ($episode->isSpecial() === $current->isSpecial()) {
                array_unshift($before, $episode);
            }
        }

        return $before;
    }
}
