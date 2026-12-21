<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\FileMatching;

/**
 * Turns movies and shows into cards. The titles it is given must be ones the
 * account may see.
 */
class Cards
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
        private readonly StateOverview $states,
        private readonly ViewingService $viewing,
        private readonly FileMatching $files,
    ) {
    }

    /**
     * @param list<Title> $titles
     * @param bool        $detailed with duration, resolution and quick play of movies, for the list view
     *
     * @return list<Card> in the order given
     */
    public function of(Actor $actor, int $profileId, array $titles, bool $detailed = false): array
    {
        $movies = $shows = [];

        foreach ($titles as $title) {
            if ($title->kind === TitleKind::Movie) {
                $movies[] = $title->id;
            } else {
                $shows[] = $title->id;
            }
        }

        $states  = $this->states->of($profileId, $movies, $shows);
        $posters = $this->artwork->urls([...$movies, ...$shows], Artwork::POSTER);
        $play    = $detailed && $movies !== [] ? $this->quickPlay($actor, $profileId, $movies) : [];
        $sizes   = $this->files->resolutions(array_values(array_map(static fn (TitleFile $f): int => $f->file->id, $play)));

        return array_map(static function (Title $title) use ($states, $posters, $play, $sizes): Card {
            $state                   = $states[$title->id];
            [$percent, $minutesLeft] = Card::position($state->positionMs, $state->durationMs);
            $file                    = $play[$title->id] ?? null;

            return new Card(
                $title->id,
                $title->kind,
                $title->name,
                $title->releaseYear(),
                '/titles/' . $title->id,
                $posters[$title->id] ?? null,
                $state->state,
                $percent,
                $minutesLeft,
                $title->kind === TitleKind::Show ? $state->episodes - $state->watched : null,
                $file?->file->durationMs ?? $title->runtimeMs,
                $file === null ? null : ($sizes[$file->file->id] ?? null),
                $file?->file->id,
                positionMs: $state->positionMs,
                rating: $title->contentRating,
            );
        }, $titles);
    }

    /**
     * The file a movie plays: the one last played while it is there, otherwise
     * the first. Nothing plays from a disabled library.
     *
     * @param list<int> $movieIds
     *
     * @return array<int, TitleFile> by movie id
     */
    private function quickPlay(Actor $actor, int $profileId, array $movieIds): array
    {
        $contexts = $this->catalog->contexts($actor, $movieIds);
        $last     = $this->viewing->lastFiles($profileId, $movieIds);
        $found    = [];

        foreach ($this->catalog->filesByTitle($movieIds) as $id => $files) {
            if (! isset($contexts[$id]) || ! $contexts[$id]->enabled) {
                continue;
            }

            foreach ($files as $file) {
                if ($file->file->status === 'present' && (! isset($found[$id]) || $file->file->id === ($last[$id] ?? null))) {
                    $found[$id] = $file;
                }
            }
        }

        return $found;
    }
}
