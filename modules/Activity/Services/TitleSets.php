<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\ShowEpisodes;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleContext;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * Which titles an activity request is about, read from the catalog.
 *
 * An episode belongs to its show while a file is linked to it, present or not,
 * or while the profile has progress on it. What is left of an episode after a
 * rename or purge, with neither, does not count.
 */
class TitleSets
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ProgressRepository $progress,
    ) {
    }

    /**
     * @throws ActivityException also for a title of a library the account may not see
     */
    public function visible(Actor $actor, int $titleId): TitleContext
    {
        return $this->catalog->contexts($actor, [$titleId])[$titleId] ?? throw ActivityException::titleNotFound();
    }

    /**
     * The movies and episodes a mark on this title applies to.
     *
     * @return list<int>
     */
    public function markable(TitleContext $context, int $profileId): array
    {
        $title = $context->title;

        if ($title->kind === TitleKind::Movie || $title->kind === TitleKind::Episode) {
            return [$title->id];
        }

        $show = $this->shows([$context->top->id], $profileId)[$context->top->id]['episodes']
            ?? new ShowEpisodes($context->top->id, []);

        return $show->titleIds($title->kind === TitleKind::Season ? $title->seasonNumber : null);
    }

    /**
     * @param list<int> $showIds shows the account may see
     *
     * @return array<int, array{episodes: ShowEpisodes, titles: array<int, Title>, files: array<int, list<TitleFile>>}>
     *               by show id; `files` holds the present ones of each episode
     */
    public function shows(array $showIds, int $profileId): array
    {
        $byShow = $this->catalog->episodesOf($showIds);
        $ids    = [];

        foreach ($byShow as $episodes) {
            array_push($ids, ...array_map(static fn (Title $t): int => $t->id, $episodes));
        }

        $linked   = $this->catalog->filesByTitle($ids);
        $progress = $this->progress->of($profileId, $ids);
        $shows    = [];

        foreach ($byShow as $showId => $episodes) {
            $titles = $files = $list = [];

            foreach ($episodes as $episode) {
                if (! isset($linked[$episode->id]) && ! isset($progress[$episode->id])) {
                    continue;
                }

                $present              = $this->present($linked[$episode->id] ?? []);
                $titles[$episode->id] = $episode;
                $files[$episode->id]  = $present;
                $list[]               = new Episode(
                    $episode->id,
                    (int) $episode->seasonNumber,
                    (int) $episode->episodeNumber,
                    array_map(static fn (TitleFile $f): int => $f->file->id, $present),
                );
            }

            $shows[$showId] = ['episodes' => new ShowEpisodes($showId, $list), 'titles' => $titles, 'files' => $files];
        }

        return $shows;
    }

    /**
     * @param list<TitleFile> $files
     *
     * @return list<TitleFile> those that can be played now
     */
    public function present(array $files): array
    {
        return array_values(array_filter($files, static fn (TitleFile $f): bool => $f->file->status === 'present'));
    }
}
