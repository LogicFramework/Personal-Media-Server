<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\ContinueEntry;
use Modules\Activity\Services\Rules\ContinueWatching;
use Modules\Activity\Services\Rules\NextEpisode;
use Modules\Activity\Services\Rules\ShowEpisodes;
use Modules\Activity\Services\Rules\StateAggregator;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\PlayedTitle;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleContext;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * What a profile sees of its activity, as the API answers it (docs/API.md,
 * Activity). Only titles of libraries the account may see appear; nothing is
 * offered for playing from a disabled library or a file that is not present.
 * Neither removes anything stored.
 */
class ViewingService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly TitleSets $sets,
        private readonly ProgressRepository $progress,
        private readonly HistoryRepository $history,
        private readonly ContinueWatching $continueWatching,
        private readonly NextEpisode $nextEpisode,
        private readonly StateAggregator $aggregator,
    ) {
    }

    /**
     * Partly watched movies and one entry per show in progress, latest first (ACT-04).
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function continueWatching(Actor $actor, int $profileId, int $page, int $perPage): array
    {
        $progress = $this->progress->all($profileId);
        $contexts = $this->catalog->contexts($actor, array_keys($progress));
        $movies   = $shows = [];

        foreach ($contexts as $id => $context) {
            if (! $context->enabled) {
                continue;
            }

            if ($context->title->kind === TitleKind::Movie && $progress[$id]->state === WatchState::Partial) {
                $movies[$id] = $context->title;
            } elseif ($context->title->kind === TitleKind::Episode) {
                $shows[$context->top->id] = $context->top;
            }
        }

        $files  = array_filter(array_map($this->sets->present(...), $this->catalog->filesByTitle(array_keys($movies))));
        $movies = array_intersect_key($movies, $files);
        $titles = array_map(static fn (Title $movie): array => [$movie, null], $movies);
        $sets   = $this->sets->shows(array_keys($shows), $profileId);

        foreach ($sets as $showId => $set) {
            foreach ($set['titles'] as $id => $episode) {
                $titles[$id] = [$episode, $shows[$showId]];
                $files[$id]  = $set['files'][$id];
            }
        }

        $entries = $this->continueWatching->build(array_keys($movies), array_column($sets, 'episodes'), $progress);
        $shown   = array_slice($entries, ($page - 1) * $perPage, $perPage);
        $last    = $this->progress->filesOf($profileId, array_map(static fn (ContinueEntry $e): int => $e->titleId, $shown));

        return [
            'data' => array_map(
                function (ContinueEntry $entry) use ($titles, $files, $last): array {
                    [$title, $show] = $titles[$entry->titleId];
                    $file           = $this->preferred($files[$entry->titleId], $last[$entry->titleId] ?? null);

                    return [
                        'title'            => $this->describe($title, $show),
                        'kind'             => $entry->kind->value,
                        'position_ms'      => $entry->positionMs,
                        'duration_ms'      => $file?->file->durationMs,
                        'media_file_id'    => $file?->file->id,
                        'last_activity_at' => $this->iso($entry->lastActivityAt),
                    ];
                },
                $shown,
            ),
            'total' => count($entries),
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int} latest viewing first
     */
    public function history(Actor $actor, int $profileId, int $page, int $perPage): array
    {
        $contexts = $this->catalog->contexts($actor, $this->history->titleIds($profileId));
        $ids      = array_keys($contexts);
        $data     = [];

        foreach ($this->history->page($profileId, $ids, $perPage, ($page - 1) * $perPage) as $row) {
            $context = $contexts[(int) $row['title_id']];
            $data[]  = [
                'id'         => (int) $row['id'],
                'title'      => $this->describeContext($context),
                'started_at' => $this->iso(new DateTimeImmutable($row['started_at'])),
                'ended_at'   => $this->iso(new DateTimeImmutable($row['ended_at'])),
                'completed'  => (int) $row['completed'] === 1,
                'target'     => $row['target'],
            ];
        }

        return ['data' => $data, 'total' => $this->history->count($profileId, $ids)];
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
            $file     = $this->preferred($files, $this->progress->filesOf($profileId, [$titleId])[$titleId] ?? null);

            return [
                'title_id'       => $titleId,
                'state'          => ($progress->state ?? WatchState::Unwatched)->value,
                'position_ms'    => $progress?->resumePositionMs() ?? 0,
                'duration_ms'    => $file?->file->durationMs ?? $progress?->durationMs,
                'media_file_id'  => $file?->file->id,
                'play_count'     => $progress->playCount ?? 0,
                'last_played_at' => $progress === null ? null : $this->iso($progress->lastPlayedAt),
            ];
        }

        $show      = $this->sets->shows([$context->top->id], $profileId)[$context->top->id]['episodes']
            ?? new ShowEpisodes($context->top->id, []);
        $progress  = $this->progress->of($profileId, $show->titleIds());
        $aggregate = $title->kind === TitleKind::Season
            ? $this->aggregator->season($show, (int) $title->seasonNumber, $progress)
            : $this->aggregator->show($show, $progress);

        return [
            'title_id' => $titleId,
            'state'    => $aggregate->state->value,
            'episodes' => $aggregate->total,
            'watched'  => $aggregate->watched,
            'partial'  => $aggregate->partial,
        ];
    }

    /**
     * The episode to offer after one (ACT-05).
     *
     * @param int|null $playedFileId the file just played; without it, the one last played
     *
     * @return array<string, mixed>|null null after the last episode and for anything but an episode
     *
     * @throws ActivityException
     */
    public function next(Actor $actor, int $profileId, int $titleId, ?int $playedFileId): ?array
    {
        $context = $this->sets->visible($actor, $titleId);

        if ($context->title->kind !== TitleKind::Episode || ! $context->enabled) {
            return null;
        }

        $show = $this->sets->shows([$context->top->id], $profileId)[$context->top->id];

        $playedFileId ??= $this->preferred(
            $show['files'][$titleId] ?? [],
            $this->progress->filesOf($profileId, [$titleId])[$titleId] ?? null,
        )?->file->id;
        $next = $this->nextEpisode->after($show['episodes'], $titleId, $playedFileId);

        if ($next === null) {
            return null;
        }

        $id       = $next->titleId;
        $progress = $this->progress->of($profileId, [$id])[$id] ?? null;
        $file     = $this->preferred($show['files'][$id], $this->progress->filesOf($profileId, [$id])[$id] ?? null);

        return [
            'title'         => $this->describe($show['titles'][$id], $context->top),
            'media_file_id' => $file?->file->id,
            'position_ms'   => $progress?->resumePositionMs() ?? 0,
            'duration_ms'   => $file?->file->durationMs,
        ];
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
                $nextPart = $this->preferred($this->sets->present($linked), $title->nextPartFileId)?->file->id === $title->nextPartFileId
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
     * The file to play: the one last played while it is there, otherwise the first.
     *
     * @param list<TitleFile> $files
     */
    private function preferred(array $files, ?int $fileId): ?TitleFile
    {
        foreach ($files as $file) {
            if ($file->file->id === $fileId) {
                return $file;
            }
        }

        return $files[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function describeContext(TitleContext $context): array
    {
        return $this->describe($context->title, $context->title->id === $context->top->id ? null : $context->top);
    }

    /** @return array<string, mixed> */
    private function describe(Title $title, ?Title $show): array
    {
        return [
            'id'             => $title->id,
            'kind'           => $title->kind->value,
            'name'           => $title->name,
            'year'           => $title->year,
            'season_number'  => $title->seasonNumber,
            'episode_number' => $title->episodeNumber,
            'show'           => $show === null ? null : ['id' => $show->id, 'name' => $show->name, 'year' => $show->year],
        ];
    }

    private function iso(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
