<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Cast;

use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * The picture the player shows while a stream is being prepared: for a movie its
 * backdrop, else its poster; for an episode its still, else the show's backdrop,
 * else the show's poster. Only titles the account may see have one.
 */
final class PlayerCover
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
    ) {
    }

    /**
     * @return string|null address on this server, null when there is no picture
     */
    public function urlOf(Actor $actor, ?int $titleId): ?string
    {
        $title = $titleId === null ? null : $this->catalog->find($actor, $titleId);

        if ($title === null) {
            return null;
        }

        if ($title->kind === TitleKind::Episode) {
            $still = $this->artwork->urls([$title->id], Artwork::STILL)[$title->id] ?? null;
            $show  = $this->catalog->top($title);

            return $still ?? ($show === null ? null : $this->ofTitle($show->id));
        }

        return $this->ofTitle($title->id);
    }

    private function ofTitle(int $id): ?string
    {
        return $this->artwork->urls([$id], Artwork::BACKDROP)[$id]
            ?? $this->artwork->urls([$id], Artwork::POSTER)[$id]
            ?? null;
    }
}
