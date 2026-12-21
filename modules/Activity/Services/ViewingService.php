<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\AggregateState;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\ShowEpisodes;
use Modules\Activity\Services\Rules\StateAggregator;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\PlayedTitle;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * The state of a profile's titles: where to resume a movie or episode, the derived state of a
 * season or show (ACT-03), and where a player opening a file starts. Only titles of libraries the
 * account may see appear. "Continue watching" is ContinueList, the history WatchHistory, what
 * comes next in a show NextUp.
 */
class ViewingService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly TitleSets $sets,
        private readonly ProgressRepository $progress,
        private readonly StateAggregator $aggregator,
    ) {
    }

    /**
     * The profile's state of one title: where to resume a movie or episode, and
     * the derived state of a season or show (ACT-03).
     *
     * @return array<string, mixed>
     *
     * @throws ActivityException
     */
    public function state(Actor $actor, int $profileId, int $titleId): array
    {
        $context = $this->sets->visible($actor, $titleId);
        $title   = $context->title;

        if ($title->kind === TitleKind::Movie || $title->kind === TitleKind::Episode) {
            $progress = $this->progress->of($profileId, [$titleId])[$titleId] ?? null;
            $files    = $context->enabled ? $this->sets->present($this->catalog->filesByTitle([$titleId])[$titleId] ?? []) : [];
            $file     = ViewingFormat::preferred($files, $this->progress->filesOf($profileId, [$titleId])[$titleId] ?? null);

            return [
                'title_id'       => $titleId,
                'state'          => ($progress->state ?? WatchState::Unwatched)->value,
                'position_ms'    => $progress?->resumePositionMs() ?? 0,
                'duration_ms'    => $file?->file->durationMs ?? $progress?->durationMs,
                'media_file_id'  => $file?->file->id,
                'play_count'     => $progress->playCount ?? 0,
                'last_played_at' => $progress === null ? null : ViewingFormat::iso($progress->lastPlayedAt),
            ];
        }

        $show      = $this->sets->shows([$context->top->id], $profileId)[$context->top->id]['episodes']
            ?? new ShowEpisodes($context->top->id, []);
        $progress  = $this->progress->of($profileId, $show->titleIds());
        $aggregate = $title->kind === TitleKind::Season
            ? $this->aggregator->season($show, (int) $title->seasonNumber, $progress)
            : $this->aggregator->show($show, $progress);

        return ['title_id' => $titleId] + $this->totals($aggregate);
    }

    /** @return array{state: string, episodes: int, watched: int, partial: int} */
    private function totals(AggregateState $aggregate): array
    {
        return [
            'state'    => $aggregate->state->value,
            'episodes' => $aggregate->total,
            'watched'  => $aggregate->watched,
            'partial'  => $aggregate->partial,
        ];
    }

    /**
     * The state of every season of a show, working the show out once; what
     * state() says about one season.
     *
     * @return array<int, array{state: string, episodes: int, watched: int, partial: int}> by season number
     *
     * @throws ActivityException
     */
    public function seasonStates(Actor $actor, int $profileId, int $showId): array
    {
        $this->sets->visible($actor, $showId);

        $show     = $this->sets->shows([$showId], $profileId)[$showId]['episodes'] ?? new ShowEpisodes($showId, []);
        $progress = $this->progress->of($profileId, $show->titleIds());
        $states   = [];

        foreach (array_unique(array_column($show->episodes, 'seasonNumber')) as $number) {
            $states[$number] = $this->totals($this->aggregator->season($show, $number, $progress));
        }

        return $states;
    }

    /**
     * What a player needs when it opens one file: where this profile resumes in
     * it, a movie or episode it plays (null for a file the catalog has not
     * linked) and the file of the following part. The caller has checked that
     * the account may play the file.
     *
     * @return array{title_id: int|null, position_ms: int, next_part_file_id: int|null}
     */
    public function opening(int $profileId, int $mediaFileId): array
    {
        $played   = $this->catalog->playedBy($mediaFileId);
        $ids      = array_map(static fn (PlayedTitle $t): int => $t->titleId, $played);
        $progress = $this->progress->of($profileId, $ids);
        $last     = $this->progress->filesOf($profileId, $ids);
        $files    = $this->catalog->filesByTitle($ids);
        $position = 0;
        $nextPart = null;

        foreach ($played as $title) {
            $linked = $files[$title->titleId] ?? [];

            $stored = $progress[$title->titleId] ?? null;

            if ($position === 0 && $stored !== null && $this->sameStretch($linked, $mediaFileId, $last[$title->titleId] ?? null)) {
                $position = $stored->resumePositionMs();
            }

            if ($nextPart === null && $title->nextPartFileId !== null) {
                $nextPart = ViewingFormat::preferred($this->sets->present($linked), $title->nextPartFileId)?->file->id === $title->nextPartFileId
                    ? $title->nextPartFileId
                    : null;
            }
        }

        // A session cannot begin in the last second of a file, or beyond it.
        $duration = $played[0]->durationMs ?? null;

        if ($duration !== null && $position > $duration - 1000) {
            $position = 0;
        }

        return ['title_id' => $ids[0] ?? null, 'position_ms' => $position, 'next_part_file_id' => $nextPart];
    }

    /**
     * Whether a position stored for one file of a title means the same place in
     * another: the file itself or another version of the same part.
     *
     * @param list<TitleFile> $files of the title
     * @param int|null        $storedFileId the file the position belongs to, when known
     */
    private function sameStretch(array $files, int $fileId, ?int $storedFileId): bool
    {
        if ($storedFileId === $fileId) {
            return true;
        }

        $parts = [];

        foreach ($files as $file) {
            $parts[$file->file->id] = $file->part;
        }

        if ($storedFileId !== null && isset($parts[$storedFileId])) {
            return $parts[$storedFileId] === ($parts[$fileId] ?? null);
        }

        // The file played is gone: only a title that is not split into parts can tell.
        return count(array_unique($parts)) === 1;
    }

    /**
     * What a profile has done with each of some movies or episodes the caller
     * may show.
     *
     * @param list<int> $titleIds
     *
     * @return array<int, Progress> by title id; unwatched ones are absent
     */
    public function progressOf(int $profileId, array $titleIds): array
    {
        return $this->progress->of($profileId, $titleIds);
    }

    /**
     * The file last played of each of some titles that has one.
     *
     * @param list<int> $titleIds
     *
     * @return array<int, int>
     */
    public function lastFiles(int $profileId, array $titleIds): array
    {
        return $this->progress->filesOf($profileId, $titleIds);
    }
}
