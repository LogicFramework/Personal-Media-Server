<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\AggregateState;
use Modules\Activity\Services\Rules\ContinueEntry;
use Modules\Activity\Services\Rules\ContinueWatching;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\NextEpisode;
use Modules\Activity\Services\Rules\Progress;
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
        $progress          = $this->progress->all($profileId);
        [$movies, $shows]  = $this->started($actor, $profileId, $progress);
        [$entries, $found] = $this->entries($profileId, $movies, $shows, $progress);

        return [
            'data'  => $this->entryData($profileId, array_slice($entries, ($page - 1) * $perPage, $perPage), $found),
            'total' => count($entries),
        ];
    }

    /**
     * The first entries of continueWatching() without working out the rest:
     * only as many shows are loaded as it takes, the most recent first.
     *
     * @return list<array<string, mixed>>
     */
    public function continueLatest(Actor $actor, int $profileId, int $limit): array
    {
        $progress         = $this->progress->all($profileId);
        [$movies, $shows] = $this->started($actor, $profileId, $progress);
        $places           = $this->catalog->placesOf(array_keys($progress));
        $activity         = [];

        // An entry is as recent as the latest progress on its movie or show.
        foreach ($progress as $id => $own) {
            $top = $places[$id]['top'] ?? null;

            if (isset($movies[$id]) || isset($shows[$top])) {
                $activity[$top] = isset($activity[$top]) ? max($activity[$top], $own->lastPlayedAt) : $own->lastPlayedAt;
            }
        }

        uasort($activity, static fn (DateTimeInterface $a, DateTimeInterface $b): int => $b <=> $a);
        $entries = $found = [];

        foreach (array_chunk(array_keys($activity), max(1, $limit)) as $batch) {
            // What follows is older than everything already found.
            if (count($entries) >= $limit && $activity[$batch[0]] < $entries[$limit - 1]->lastActivityAt) {
                break;
            }

            $wanted          = array_flip($batch);
            [$more, $titles] = $this->entries($profileId, array_intersect_key($movies, $wanted), array_intersect_key($shows, $wanted), $progress);
            $entries         = [...$entries, ...$more];
            $found          += $titles;
            usort($entries, static fn (ContinueEntry $a, ContinueEntry $b): int => [$b->lastActivityAt, $a->titleId]
                <=> [$a->lastActivityAt, $b->titleId]);
        }

        return $this->entryData($profileId, array_slice($entries, 0, $limit), $found);
    }

    /**
     * What "Continue watching" may be made of: partly watched movies and shows
     * with progress, of libraries that can be played from, that the profile did
     * not take off.
     *
     * @param array<int, Progress> $progress
     *
     * @return array{array<int, Title>, array<int, Title>} movies and shows by id
     */
    private function started(Actor $actor, int $profileId, array $progress): array
    {
        $movies = $shows = [];
        $hidden = $this->progress->hidden($profileId);

        foreach ($this->catalog->contexts($actor, array_keys($progress)) as $id => $context) {
            if (! $context->enabled || isset($hidden[$id])) {
                continue;
            }

            if ($context->title->kind === TitleKind::Movie && $progress[$id]->state === WatchState::Partial) {
                $movies[$id] = $context->title;
            } elseif ($context->title->kind === TitleKind::Episode) {
                $shows[$context->top->id] = $context->top;
            }
        }

        return [$movies, $shows];
    }

    /**
     * @param array<int, Title>    $movies
     * @param array<int, Title>    $shows
     * @param array<int, Progress> $progress
     *
     * @return array{list<ContinueEntry>, array<int, array{Title, Title|null, list<TitleFile>}>}
     *               the entries in order, and each title with its show and present files
     */
    private function entries(int $profileId, array $movies, array $shows, array $progress): array
    {
        $files  = array_filter(array_map($this->sets->present(...), $this->catalog->filesByTitle(array_keys($movies))));
        $movies = array_intersect_key($movies, $files);
        $found  = [];

        foreach ($movies as $id => $movie) {
            $found[$id] = [$movie, null, $files[$id]];
        }

        $sets = $this->sets->shows(array_keys($shows), $profileId);

        foreach ($sets as $showId => $set) {
            foreach ($set['titles'] as $id => $episode) {
                $found[$id] = [$episode, $shows[$showId], $set['files'][$id]];
            }
        }

        return [$this->continueWatching->build(array_keys($movies), array_column($sets, 'episodes'), $progress), $found];
    }

    /**
     * @param list<ContinueEntry>                                      $entries
     * @param array<int, array{Title, Title|null, list<TitleFile>}> $found
     *
     * @return list<array<string, mixed>>
     */
    private function entryData(int $profileId, array $entries, array $found): array
    {
        $last = $this->progress->filesOf($profileId, array_map(static fn (ContinueEntry $e): int => $e->titleId, $entries));

        return array_map(
            function (ContinueEntry $entry) use ($found, $last): array {
                [$title, $show, $files] = $found[$entry->titleId];
                $file                   = $this->preferred($files, $last[$entry->titleId] ?? null);

                return [
                    'title'            => $this->describe($title, $show),
                    'kind'             => $entry->kind->value,
                    'position_ms'      => $entry->positionMs,
                    'duration_ms'      => $file?->file->durationMs,
                    'media_file_id'    => $file?->file->id,
                    'last_activity_at' => $this->iso($entry->lastActivityAt),
                ];
            },
            $entries,
        );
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
                'title'      => $this->describeContext($context),
                'started_at' => $this->iso(new DateTimeImmutable($row['started_at'])),
                'ended_at'   => $this->iso(new DateTimeImmutable($row['ended_at'])),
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

        return $this->entry($show, $next->titleId, $context->top, $profileId);
    }

    /**
     * The episodes either side of the one a file plays, for the previous and
     * next buttons of the player. Missing episodes are skipped; each side is
     * null when there is none.
     *
     * @return array{previous: array<string, mixed>|null, next: array<string, mixed>|null}
     */
    public function neighbours(Actor $actor, int $profileId, int $mediaFileId): array
    {
        $none = ['previous' => null, 'next' => null];

        foreach ($this->catalog->playedBy($mediaFileId) as $played) {
            try {
                $context = $this->sets->visible($actor, $played->titleId);
            } catch (ActivityException) {
                continue;
            }

            if ($context->title->kind !== TitleKind::Episode || ! $context->enabled) {
                continue;
            }

            $show     = $this->sets->shows([$context->top->id], $profileId)[$context->top->id];
            $previous = $this->nextEpisode->before($show['episodes'], $played->titleId, $mediaFileId);
            $next     = $this->nextEpisode->after($show['episodes'], $played->titleId, $mediaFileId);

            return [
                'previous' => $previous === null ? null : $this->entry($show, $previous->titleId, $context->top, $profileId),
                'next'     => $next === null ? null : $this->entry($show, $next->titleId, $context->top, $profileId),
            ];
        }

        return $none;
    }

    /**
     * @param array<string, mixed> $show one element of SetLoader::shows()
     *
     * @return array<string, mixed>
     */
    private function entry(array $show, int $id, Title $top, int $profileId): array
    {
        $progress = $this->progress->of($profileId, [$id])[$id] ?? null;
        $file     = $this->preferred($show['files'][$id], $this->progress->filesOf($profileId, [$id])[$id] ?? null);

        return [
            'title'         => $this->describe($show['titles'][$id], $top),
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
     * Where a show goes on for a profile: the episode of "Continue watching";
     * for a show never played, or whose later episodes are all watched, the
     * first episode still to watch; for a watched one, the first again.
     *
     * @return array{title: Title, fileId: int, positionMs: int, kind: string}|null
     *               kind: "resume", "next", "start" or "again"; null when nothing can be played
     *
     * @throws ActivityException
     */
    public function upNext(Actor $actor, int $profileId, int $showId): ?array
    {
        $context = $this->sets->visible($actor, $showId);

        if (! $context->enabled || $context->title->kind !== TitleKind::Show) {
            return null;
        }

        $show = $this->sets->shows([$showId], $profileId)[$showId] ?? null;

        if ($show === null) {
            return null;
        }

        $progress = $this->progress->of($profileId, $show['episodes']->titleIds());
        $entry    = $this->continueWatching->build([], [$show['episodes']], $progress)[0] ?? null;
        $id       = $entry?->titleId;
        $kind     = $entry?->kind->value === 'resume' ? 'resume' : 'next';

        if ($id === null) {
            // Regular episodes before specials.
            $playable = array_values(array_filter($show['episodes']->episodes, static fn (Episode $e): bool => $e->isPlayable()));
            usort($playable, static fn (Episode $a, Episode $b): int => $a->isSpecial() <=> $b->isSpecial());
            $open = array_values(array_filter(
                $playable,
                static fn (Episode $e): bool => ($progress[$e->titleId] ?? null)?->state !== WatchState::Watched,
            ));

            if ($playable === []) {
                return null;
            }

            $id   = ($open[0] ?? $playable[0])->titleId;
            $kind = match (true) {
                $open === []    => 'again',
                $progress === [] => 'start',
                default          => 'next',
            };
        }

        $file = $this->preferred($show['files'][$id], $this->progress->filesOf($profileId, [$id])[$id] ?? null);

        return $file === null ? null : [
            'title'      => $show['titles'][$id],
            'fileId'     => $file->file->id,
            'positionMs' => ($progress[$id] ?? null)?->resumePositionMs() ?? 0,
            'kind'       => $kind,
        ];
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
