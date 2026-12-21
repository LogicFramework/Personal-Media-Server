<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeInterface;
use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\ContinueEntry;
use Modules\Activity\Services\Rules\ContinueWatching;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * "Continue watching": partly watched movies and one entry per show in progress, latest first
 * (ACT-04). Only titles of libraries the account may see and play from appear.
 */
class ContinueList
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly TitleSets $sets,
        private readonly ProgressRepository $progress,
        private readonly ContinueWatching $continueWatching,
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
                $file                   = ViewingFormat::preferred($files, $last[$entry->titleId] ?? null);

                return [
                    'title'            => ViewingFormat::describe($title, $show),
                    'kind'             => $entry->kind->value,
                    'position_ms'      => $entry->positionMs,
                    'duration_ms'      => $file?->file->durationMs,
                    'media_file_id'    => $file?->file->id,
                    'last_activity_at' => ViewingFormat::iso($entry->lastActivityAt),
                ];
            },
            $entries,
        );
    }
}
