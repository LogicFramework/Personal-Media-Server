<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use DateInterval;
use DateTimeImmutable;
use Modules\Activity\Services\StateOverview;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\ExpectedEpisode;
use Modules\Catalog\Services\ExpectedEpisodes;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * Episodes of the shows on the server that air in the coming days (docs/UI-UX.md, Calendar).
 * Only shows of libraries the account may see appear.
 */
class Calendar
{
    /** Days shown, today included. */
    public const DAYS = 30;

    public function __construct(
        private readonly ExpectedEpisodes $expected,
        private readonly CatalogBrowser $browser,
        private readonly Artwork $artwork,
        private readonly StateOverview $states,
    ) {
    }

    /**
     * @param bool $all every show, not only those the profile has started
     *
     * @return list<array{date: string, episodes: list<array{showId: int, name: string, poster: string|null, episode: ExpectedEpisode}>}>
     *              by day, earliest first; days without an episode are left out
     */
    public function days(Actor $actor, int $profileId, bool $all, DateTimeImmutable $today): array
    {
        $airing = $this->expected->airing(
            $today->format('Y-m-d'),
            $today->add(new DateInterval('P' . (self::DAYS - 1) . 'D'))->format('Y-m-d'),
        );
        $ids = array_values(array_unique(array_column($airing, 'showId')));

        if ($ids === []) {
            return [];
        }

        $names = [];

        foreach ($this->browser->first($actor, new BrowseQuery([TitleKind::Show], onlyIds: $ids), count($ids)) as $show) {
            $names[$show->id] = $show->name;
        }

        if (! $all) {
            $names = array_intersect_key($names, $this->states->played($profileId));
        }

        $posters = $this->artwork->urls(array_keys($names), Artwork::POSTER);
        $days    = [];

        foreach ($airing as ['showId' => $showId, 'episode' => $episode]) {
            if (! isset($names[$showId])) {
                continue;
            }

            $days[(string) $episode->airDate][] = [
                'showId'  => $showId,
                'name'    => $names[$showId],
                'poster'  => $posters[$showId] ?? null,
                'episode' => $episode,
            ];
        }

        $list = [];

        foreach ($days as $date => $episodes) {
            $list[] = ['date' => (string) $date, 'episodes' => $episodes];
        }

        return $list;
    }
}
