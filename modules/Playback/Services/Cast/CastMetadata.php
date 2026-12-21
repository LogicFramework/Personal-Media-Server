<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Cast;

use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\ArtworkFile;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * What a television shows about the file it plays: the name of the movie or
 * show, the episode, and a poster.
 */
class CastMetadata
{
    public function __construct(
        private readonly ViewingService $viewing,
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
    ) {
    }

    /**
     * @return array{title: string, subtitle: ?string, picture: ?ArtworkFile}
     */
    public function of(Actor $actor, int $profileId, int $mediaFileId, string $fileName): array
    {
        $titleId = $this->viewing->opening($profileId, $mediaFileId)['title_id'];
        $found   = $titleId === null ? null : ($this->catalog->contexts($actor, [$titleId])[$titleId] ?? null);

        if ($found === null || trim($found->top->name) === '') {
            return ['title' => $fileName, 'subtitle' => null, 'picture' => null];
        }

        $title = $found->title;

        if ($title->kind !== TitleKind::Episode) {
            return [
                'title'    => $found->top->name,
                'subtitle' => null,
                'picture'  => $this->artwork->file($title->id, Artwork::POSTER) ?? $this->artwork->file($title->id, Artwork::BACKDROP),
            ];
        }

        $episode = lang('Playback.player.episodeLabel', [(string) $title->seasonNumber, (string) $title->episodeNumber]);

        return [
            'title'    => $found->top->name,
            'subtitle' => implode(' · ', array_filter([$episode, trim($title->name)])),
            'picture'  => $this->artwork->file($found->top->id, Artwork::POSTER) ?? $this->artwork->file($title->id, Artwork::STILL),
        ];
    }
}
