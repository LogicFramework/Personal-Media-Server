<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Modules\Catalog\Repositories\ExpectedEpisodeRepository;

/**
 * Which episodes of the shows in the library have aired and have no file (ADM-06). TMDB says what
 * a show has; the library says what it holds. Nothing is changed in either: the report is read
 * from both whenever it is asked for.
 */
class ExpectedEpisodes
{
    /** A show with something airing or not yet dated is asked about daily. */
    private const AIRING_DAYS = 1;

    /** A show that is over, or between seasons, once a month. */
    private const QUIET_DAYS = 30;

    /** An episode that aired this recently still counts as airing, for scheduling. */
    private const RECENT_DAYS = 45;

    /**
     * An aired episode in a season the library has no file of is reported only this recently,
     * so that a few seasons of an old show do not bring every other one with them.
     */
    private const NEW_SEASON_DAYS = 90;

    public function __construct(private readonly ExpectedEpisodeRepository $episodes)
    {
    }

    /**
     * @return list<ExpectedShow>
     */
    public function due(int $limit, ?DateTimeImmutable $now = null): array
    {
        return $this->episodes->due($this->stamp($now), $limit);
    }

    public function hasDue(?DateTimeImmutable $now = null): bool
    {
        return $this->due(1, $now) !== [];
    }

    /**
     * @param array<int, list<ExpectedEpisode>> $seasons fetched, by season number
     * @param list<int>                         $listed  every season number TMDB lists, specials included
     *
     * @return bool false when the show is no longer the one that was asked about
     */
    public function store(ExpectedShow $show, array $seasons, array $listed, ?DateTimeImmutable $now = null): bool
    {
        $now = $this->utc($now);

        return $this->episodes->store($show, $seasons, $listed, $now->format('Y-m-d H:i:s'), $this->nextCheck($seasons, $now)->format('Y-m-d H:i:s'));
    }

    /** Forgets what is stored of a show. */
    public function forget(int $showId): void
    {
        $this->episodes->forget($showId);
    }

    /**
     * Shows with at least one aired episode without a file, or something still to come; alphabetical.
     *
     * @return list<ShowGaps>
     */
    public function report(?DateTimeImmutable $now = null): array
    {
        $now    = $this->utc($now);
        $today  = $now->format('Y-m-d');
        $recent = $now->sub(new DateInterval('P' . self::NEW_SEASON_DAYS . 'D'))->format('Y-m-d');
        $shows  = [];

        foreach ($this->episodes->lacking($today, $recent) as $row) {
            $episode = new ExpectedEpisode($row['season'], $row['episode'], $row['title'], $row['air_date']);
            $id      = $row['show_id'];
            $shows[$id] ??= ['name' => $row['name'], 'year' => $row['year'], 'missing' => [], 'coming' => []];

            if ($row['air_date'] !== null && $row['air_date'] <= $today) {
                $shows[$id]['missing'][] = $episode;
            } else {
                $shows[$id]['coming'][] = $episode;
            }
        }

        $report = [];

        foreach ($shows as $id => $show) {
            $coming   = $show['coming'];
            $dated    = array_values(array_filter($coming, static fn (ExpectedEpisode $e): bool => $e->airDate !== null));
            $report[] = new ShowGaps($id, $show['name'], $show['year'], $show['missing'], $dated[0] ?? null, count($coming));
        }

        // A show with only unaired episodes has nothing to look for yet.
        return array_values(array_filter($report, static fn (ShowGaps $s): bool => $s->missing !== []));
    }

    /**
     * Episodes that air between two days (`YYYY-MM-DD`, both included), earliest first.
     *
     * @return list<array{showId: int, episode: ExpectedEpisode}>
     */
    public function airing(string $from, string $to): array
    {
        return array_map(static fn (array $r): array => [
            'showId'  => $r['show_id'],
            'episode' => new ExpectedEpisode($r['season'], $r['episode'], $r['title'], $r['air_date']),
        ], $this->episodes->airing($from, $to));
    }

    /**
     * The aired episodes of one show that have no file, by season and number.
     *
     * @return array<int, array<int, ExpectedEpisode>>
     */
    public function missingOf(int $showId, ?DateTimeImmutable $now = null): array
    {
        $missing = [];

        foreach ($this->report($now) as $show) {
            if ($show->showId !== $showId) {
                continue;
            }

            foreach ($show->missing as $episode) {
                $missing[$episode->season][$episode->episode] = $episode;
            }
        }

        return $missing;
    }

    /**
     * Soon after an episode aired or while one still has to, later when the show is quiet. An
     * episode without a date only counts in the newest season fetched: old ones may never get one.
     *
     * @param array<int, list<ExpectedEpisode>> $seasons
     */
    private function nextCheck(array $seasons, DateTimeImmutable $now): DateTimeImmutable
    {
        $recent = $now->sub(new DateInterval('P' . self::RECENT_DAYS . 'D'))->format('Y-m-d');
        $newest = $seasons === [] ? null : max(array_keys($seasons));

        foreach ($seasons as $number => $episodes) {
            foreach ($episodes as $episode) {
                if ($episode->airDate === null ? $number === $newest : $episode->airDate >= $recent) {
                    return $now->add(new DateInterval('P' . self::AIRING_DAYS . 'D'));
                }
            }
        }

        return $now->add(new DateInterval('P' . self::QUIET_DAYS . 'D'));
    }

    private function stamp(?DateTimeImmutable $now): string
    {
        return $this->utc($now)->format('Y-m-d H:i:s');
    }

    private function utc(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
    }
}
