<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Activity\Events\TasteChanged;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\ImportMerge;
use Modules\Activity\Services\Rules\ManualMarking;
use Modules\Activity\Services\Rules\ProgressRecorder;
use Modules\Activity\Services\Rules\ProgressRules;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\PlayedTitle;
use Modules\Catalog\Services\TitleContext;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * Changes to what a profile has watched: reports of a player (ACT-01) and
 * manual marks (ACT-06).
 */
class ProgressService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly TitleSets $sets,
        private readonly ProgressRepository $progress,
        private readonly HistoryRepository $history,
        private readonly ProgressRules $rules,
        private readonly ProgressRecorder $recorder,
        private readonly ManualMarking $marking,
        private readonly int $historyGapSeconds,
        private readonly ImportMerge $imports = new ImportMerge(),
    ) {
    }

    /**
     * A player's position in a media file. The caller has checked that the
     * profile may play the file. A file the catalog has not linked to a movie
     * or episode records nothing.
     *
     * @param int    $positionMs in the file's own time
     * @param bool   $ended      the player reached the end of the file
     * @param string $target     "browser" or "cast"
     *
     * @throws InvalidArgumentException when the position is negative
     */
    public function report(int $profileId, int $mediaFileId, int $positionMs, bool $ended, string $target): void
    {
        $played = $this->catalog->playedBy($mediaFileId);

        if ($played === []) {
            return;
        }

        $finished = false;

        $this->progress->transaction($profileId, function () use ($profileId, $mediaFileId, $positionMs, $ended, $target, $played, &$finished): void {
            $at      = Time::now('UTC');
            $ids     = array_map(static fn (PlayedTitle $t): int => $t->titleId, $played);
            $current = $this->progress->of($profileId, $ids);

            foreach ($played as $title) {
                $before = $current[$title->titleId] ?? null;
                $last   = $title->nextPartFileId === null;
                $after  = $this->recorder->record($before, $positionMs, $title->durationMs, $at, $ended, $last);

                // Too early to count: what is stored stays as it is.
                if ($after === null || $after === $before) {
                    continue;
                }

                $fileId = $mediaFileId;

                // The end of one part of several: the title goes on in the next one.
                if (! $last && ($ended || $this->rules->reachesWatched($positionMs, $title->durationMs))) {
                    $after  = $after->atStartOfNextPart();
                    $fileId = $title->nextPartFileId;
                }

                $this->progress->save($profileId, $title->titleId, $after, $fileId);
                $this->log($profileId, $title->titleId, $target, $at, $after->state === WatchState::Watched);
                $finished = $finished || ($after->state === WatchState::Watched && $before?->state !== WatchState::Watched);

                // Played again: back on "Continue watching" if it was taken off.
                $this->progress->unhide($profileId, [$title->titleId]);
            }
        });

        if ($finished) {
            $this->tasteChanged($profileId);
        }
    }

    /**
     * Marks a movie, episode, season or show as watched.
     *
     * @throws ActivityException
     */
    public function markWatched(Actor $actor, int $profileId, int $titleId): void
    {
        $title = $this->sets->visible($actor, $titleId);

        $changed = false;

        $this->progress->transaction($profileId, function () use ($profileId, $title, &$changed): void {
            $ids     = $this->sets->markable($title, $profileId);
            $changes = $this->marking->markWatched($ids, $this->progress->of($profileId, $ids), Time::now('UTC'));

            foreach ($changes as $id => $progress) {
                $this->progress->save($profileId, $id, $progress);
            }

            // Titles already watched are skipped, so any change is one that became watched.
            $changed = $changes !== [];
        });

        if ($changed) {
            $this->tasteChanged($profileId);
        }
    }

    /** What is suggested to the profile may change (Discovery listens). */
    private function tasteChanged(int $profileId): void
    {
        Events::trigger(TasteChanged::EVENT, new TasteChanged($profileId));
    }

    /**
     * Watch history from another server (ADM-10), already matched to movies and episodes. Only
     * titles the account may see count; nothing already here is lowered (ImportMerge). The time
     * the other server last played a title becomes its last-played time here; no viewing is
     * added to the watch history, which records viewings on this server. Running it again changes
     * nothing.
     *
     * @param list<ImportedViewing> $viewings
     * @param bool                  $dryRun   count what would change and store nothing
     *
     * @return array{watched: int, resumed: int, kept: int, too_short: int, hidden: int} titles by outcome;
     *                                                                                 hidden: not visible to the account
     */
    public function import(Actor $actor, int $profileId, array $viewings, bool $dryRun = false): array
    {
        $counts = [ImportMerge::WATCHED => 0, ImportMerge::RESUMED => 0, ImportMerge::KEPT => 0, ImportMerge::TOO_SHORT => 0, 'hidden' => 0];

        if ($viewings === []) {
            return $counts;
        }

        $ids     = array_values(array_unique(array_map(static fn (ImportedViewing $v): int => $v->titleId, $viewings)));
        $visible = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->catalog->contexts($actor, $chunk) as $id => $context) {
                if ($context->title->kind === TitleKind::Movie || $context->title->kind === TitleKind::Episode) {
                    $visible[$id] = true;
                }
            }
        }

        $work = function () use ($profileId, $viewings, $visible, $dryRun, &$counts): void {
            $now     = Time::now('UTC');
            $current = [];

            foreach (array_chunk(array_keys($visible), 500) as $chunk) {
                $current += $this->progress->of($profileId, $chunk);
            }

            foreach ($viewings as $viewing) {
                if (! isset($visible[$viewing->titleId])) {
                    $counts['hidden']++;

                    continue;
                }

                [$outcome, $after] = $this->imports->merge($current[$viewing->titleId] ?? null, $viewing, $now);
                $counts[$outcome]++;

                if ($after === null) {
                    continue;
                }

                // A title named twice by the other server is merged with what the first gave.
                $current[$viewing->titleId] = $after;

                if (! $dryRun) {
                    $this->progress->save($profileId, $viewing->titleId, $after);
                }
            }
        };

        if ($dryRun) {
            $work();
        } else {
            $this->progress->transaction($profileId, $work);
        }

        return $counts;
    }

    /**
     * Makes a movie, episode, season or show unwatched. History stays.
     *
     * @throws ActivityException
     */
    public function clearWatched(Actor $actor, int $profileId, int $titleId): void
    {
        $title = $this->sets->visible($actor, $titleId);

        $this->progress->transaction($profileId, function () use ($profileId, $title): void {
            $ids = $this->sets->markable($title, $profileId);
            $this->progress->delete($profileId, $this->marking->clearWatched($ids, $this->progress->of($profileId, $ids)));
        });
    }

    /**
     * Takes the movie or show of a title off "Continue watching" for this
     * profile. What was watched, and where it stopped, stays.
     *
     * @throws ActivityException
     */
    public function removeFromContinue(Actor $actor, int $profileId, int $titleId): void
    {
        $context = $this->sets->visible($actor, $titleId);
        $whole   = new TitleContext($context->top, $context->top, $context->enabled);

        $this->progress->transaction($profileId, function () use ($profileId, $whole): void {
            // Of a show: every episode the profile has progress on.
            $this->progress->hide($profileId, $this->sets->markable($whole, $profileId));
        });
    }

    /**
     * A report continues the latest viewing of the title if that one was recent.
     * After a completed viewing, only more reports from its end continue it:
     * anything else is watching again.
     */
    private function log(int $profileId, int $titleId, string $target, DateTimeImmutable $at, bool $completed): void
    {
        $latest = $this->history->latest($profileId, $titleId, $target);
        $recent = $latest !== null
            && $at->getTimestamp() - (new DateTimeImmutable($latest['ended_at']))->getTimestamp() <= $this->historyGapSeconds;

        if ($recent && (! $latest['completed'] || $completed)) {
            $this->history->extend($latest['id'], $at, $completed);
        } else {
            $this->history->insert($profileId, $titleId, $target, $at, $completed);
        }
    }
}
