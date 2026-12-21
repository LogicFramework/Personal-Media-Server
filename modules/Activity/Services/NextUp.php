<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\ContinueWatching;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\NextEpisode;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * What to play next in a show (ACT-05): the episode after one, the episodes either side of a
 * file for the player's buttons, and where a show goes on for a profile.
 */
class NextUp
{
    public function __construct(
        private readonly TitleSets $sets,
        private readonly ProgressRepository $progress,
        private readonly Catalog $catalog,
        private readonly ContinueWatching $continueWatching,
        private readonly NextEpisode $nextEpisode,
    ) {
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

        $playedFileId ??= ViewingFormat::preferred(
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
        $file     = ViewingFormat::preferred($show['files'][$id], $this->progress->filesOf($profileId, [$id])[$id] ?? null);

        return [
            'title'         => ViewingFormat::describe($show['titles'][$id], $top),
            'media_file_id' => $file?->file->id,
            'position_ms'   => $progress?->resumePositionMs() ?? 0,
            'duration_ms'   => $file?->file->durationMs,
        ];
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

        $file = ViewingFormat::preferred($show['files'][$id], $this->progress->filesOf($profileId, [$id])[$id] ?? null);

        return $file === null ? null : [
            'title'      => $show['titles'][$id],
            'fileId'     => $file->file->id,
            'positionMs' => ($progress[$id] ?? null)?->resumePositionMs() ?? 0,
            'kind'       => $kind,
        ];
    }
}
