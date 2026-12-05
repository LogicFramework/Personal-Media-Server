<?php

declare(strict_types=1);

namespace Modules\Activity\Listeners;

use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\ListRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Catalog\Events\TitlesReplaced;
use Modules\Catalog\Services\Catalog;

/**
 * Keeps watch data with a file that now plays other titles, for example after a
 * renamed show folder or a renumbered episode (LIB-07). Runs inside the linking
 * transaction: the data moves exactly when the link does.
 *
 * Favorites and watchlist belong to movies and shows. They move with a movie;
 * with a show once its last file has gone to another show.
 */
final class MoveActivity
{
    public function __construct(
        private readonly ProgressRepository $progress,
        private readonly HistoryRepository $history,
        private readonly ListRepository $lists,
        private readonly Catalog $catalog,
    ) {
    }

    public function handle(TitlesReplaced $event): void
    {
        foreach ($event->replacements as $from => $targets) {
            foreach ($targets as $to) {
                $this->progress->copy($from, $to);
                $this->history->copy($from, $to);
            }

            $this->progress->forgetTitle($from);
            $this->history->forgetTitle($from);
        }

        $this->moveLists($event->replacements);
    }

    /**
     * @param array<int, non-empty-list<int>> $replacements
     */
    private function moveLists(array $replacements): void
    {
        $places = $this->catalog->placesOf(array_values(array_unique(array_merge(array_keys($replacements), ...$replacements))));
        $moves  = [];

        foreach ($replacements as $from => $targets) {
            if (! isset($places[$from])) {
                continue;
            }

            $left = $places[$from]['top'];

            foreach ($targets as $to) {
                $took = $places[$to]['top'] ?? $left;

                if ($took !== $left) {
                    $moves[$left][$took] = true;
                }
            }
        }

        foreach ($moves as $left => $took) {
            // A show that still has a file keeps its place in the lists.
            if (! $this->catalog->hasFiles($left)) {
                $this->lists->follow($left, array_keys($took));
            }
        }
    }
}
