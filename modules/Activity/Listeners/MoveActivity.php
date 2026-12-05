<?php

declare(strict_types=1);

namespace Modules\Activity\Listeners;

use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Catalog\Events\TitlesReplaced;

/**
 * Keeps watch data with a file that now plays other titles, for example after a
 * renamed show folder or a renumbered episode (LIB-07). Runs inside the linking
 * transaction: the data moves exactly when the link does.
 */
final class MoveActivity
{
    public function __construct(
        private readonly ProgressRepository $progress,
        private readonly HistoryRepository $history,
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
    }
}
