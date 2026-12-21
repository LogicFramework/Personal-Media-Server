<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Catalog\Services\Catalog;
use Modules\Library\Services\Actor;

/**
 * What a profile watched and when, as the history records it, and the totals the viewing
 * statistics are made of.
 */
class WatchHistory
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly HistoryRepository $history,
    ) {
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int} latest viewing first
     */
    public function history(Actor $actor, int $profileId, int $page, int $perPage): array
    {
        $visible = $this->catalog->visibleIds($actor);

        if ($visible === null) {
            return ['data' => [], 'total' => 0];
        }

        $rows     = $this->history->page($profileId, $visible, $perPage, ($page - 1) * $perPage);
        $contexts = $this->catalog->contexts($actor, array_values(array_unique(array_map(intval(...), array_column($rows, 'title_id')))));
        $data     = [];

        foreach ($rows as $row) {
            $context = $contexts[(int) $row['title_id']];
            $data[]  = [
                'id'         => (int) $row['id'],
                'title'      => ViewingFormat::describeContext($context),
                'started_at' => ViewingFormat::iso(new DateTimeImmutable($row['started_at'])),
                'ended_at'   => ViewingFormat::iso(new DateTimeImmutable($row['ended_at'])),
                'completed'  => (int) $row['completed'] === 1,
                'target'     => $row['target'],
            ];
        }

        return ['data' => $data, 'total' => $this->history->count($profileId, $visible)];
    }

    /**
     * What was watched between two times, as the history counts it: one viewing per row (reports
     * at most 30 minutes apart make one), lasting from its first report to its last, and finished
     * when the rules marked it so. Of one profile, or of everyone for null. Titles are named
     * whatever the reader may see; the caller decides what to link.
     *
     * @return array{
     *     titles: list<array{title_id: int, kind: string, name: string, viewings: int, seconds: float, completed: int, cast: int}>,
     *     months: array<string, array{viewings: int, seconds: float, cast: int}>,
     *     profiles: list<array{profile_id: int, name: string, viewings: int, seconds: float}>,
     *     firstYear: int|null
     * } `months` by `YYYY-MM` (UTC); `profiles` only for everyone
     */
    public function watchedBetween(?int $profileId, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $monthsFrom): array
    {
        $utc = static fn (DateTimeImmutable $at): string => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return [
            'titles'    => $this->history->totalsByTitle($profileId, $utc($from), $utc($to)),
            'months'    => $this->history->totalsByMonth($profileId, $utc($monthsFrom), $utc($to)),
            'profiles'  => $profileId === null ? $this->history->totalsByProfile($utc($from), $utc($to)) : [],
            'firstYear' => $this->history->firstYear($profileId),
        ];
    }
}
