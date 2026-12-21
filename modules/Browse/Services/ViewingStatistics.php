<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Services\WatchHistory;
use Modules\Catalog\Services\Catalog;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\TitleFacts;

/**
 * What a person, or the whole server, watched: hours by month, the year in numbers, the most
 * watched shows and movies, favourite genres and languages, and the browser against Cast. The
 * counting is the history's own (WatchHistory); a title the reader cannot open any more still
 * counts but is not linked. For an account with an age limit (PRO-05) such a title is not named
 * either: its name alone says what it is.
 */
class ViewingStatistics
{
    private const TOP = 10;

    private const GENRES = 8;

    private const LANGUAGES = 6;

    public function __construct(
        private readonly WatchHistory $history,
        private readonly Catalog $catalog,
        private readonly TitleFacts $facts,
    ) {
    }

    /**
     * @param int|null $profileId null for everyone (administrators)
     *
     * @return array<string, mixed> `months` (12, oldest first), `year`, `years`, `totals`, `shows`, `movies`,
     *                              `genres`, `languages`, `targets` and, for everyone, `people`
     */
    public function of(Actor $actor, ?int $profileId, int $year, ?DateTimeImmutable $now = null): array
    {
        $utc   = new DateTimeZone('UTC');
        $now   = ($now ?? new DateTimeImmutable())->setTimezone($utc);
        $from  = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), $utc);
        $to    = $from->modify('+1 year');
        $start = $now->modify('first day of this month')->setTime(0, 0)->modify('-11 months');
        $found = $this->history->watchedBetween($profileId, $from, $to, $start);

        $titles  = $found['titles'];
        $visible = $this->catalog->contexts($actor, array_column($titles, 'title_id'));
        $rank    = static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => [$b['viewings'], $b['seconds'], $a['name']] <=> [$a['viewings'], $a['seconds'], $b['name']]);

            return $rows;
        };
        $shape = fn (array $row): array => [
            'id'       => $row['title_id'],
            'name'     => $row['name'],
            'viewings' => $row['viewings'],
            'hours'    => $this->hours($row['seconds']),
            'url'      => isset($visible[$row['title_id']]) ? '/titles/' . $row['title_id'] : null,
        ];

        $named  = $this->catalog->ageLimit($actor) === null ? $titles : array_filter($titles, static fn (array $r): bool => isset($visible[$r['title_id']]));
        $shows  = array_values(array_filter($named, static fn (array $r): bool => $r['kind'] === 'show'));
        $movies = array_values(array_filter($named, static fn (array $r): bool => $r['kind'] === 'movie'));
        $facts  = $this->facts->factsOf(array_column($titles, 'title_id'));

        $genres = $languages = [];

        foreach ($titles as $row) {
            foreach ($facts['genres'][$row['title_id']] ?? [] as $genre) {
                $genres[$genre] = ($genres[$genre] ?? 0) + $row['viewings'];
            }

            $language = $facts['languages'][$row['title_id']] ?? null;

            if ($language !== null) {
                $languages[$language] = ($languages[$language] ?? 0) + $row['viewings'];
            }
        }

        arsort($genres);
        arsort($languages);

        $viewings = array_sum(array_column($titles, 'viewings'));
        $cast     = array_sum(array_column($titles, 'cast'));
        $months   = [];

        for ($month = $start; $month <= $now; $month = $month->modify('+1 month')) {
            $key            = $month->format('Y-m');
            $months[$key]   = ['month' => $month, 'hours' => $this->hours($found['months'][$key]['seconds'] ?? 0.0), 'viewings' => $found['months'][$key]['viewings'] ?? 0];
        }

        $first = $found['firstYear'] ?? (int) $now->format('Y');

        return [
            'year'      => $year,
            'years'     => range(max($first, (int) $now->format('Y') - 20), (int) $now->format('Y')),
            'months'    => array_values($months),
            'totals'    => [
                'viewings' => $viewings,
                'hours'    => $this->hours(array_sum(array_column($titles, 'seconds'))),
                'finished' => array_sum(array_column($titles, 'completed')),
                'shows'    => count(array_filter($titles, static fn (array $r): bool => $r['kind'] === 'show')),
                'movies'   => count(array_filter($titles, static fn (array $r): bool => $r['kind'] === 'movie')),
            ],
            'shows'     => array_map($shape, array_slice($rank($shows), 0, self::TOP)),
            'movies'    => array_map($shape, array_slice($rank($movies), 0, self::TOP)),
            'genres'    => array_slice($genres, 0, self::GENRES, true),
            'languages' => array_slice($languages, 0, self::LANGUAGES, true),
            'targets'   => ['browser' => $viewings - $cast, 'cast' => $cast],
            'people'    => array_map(fn (array $p): array => ['name' => $p['name'], 'viewings' => $p['viewings'], 'hours' => $this->hours($p['seconds'])], $found['profiles']),
        ];
    }

    private function hours(float $seconds): float
    {
        return round($seconds / 3600, 1);
    }
}
