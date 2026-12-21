<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\ListService;
use Modules\Activity\Services\ProfileList;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\MediaDetails;

/**
 * One title and what it holds, as the API answers them (docs/API.md): what the
 * title pages show. Null stands for a title the account may not see, and for one
 * without a file, which has no page either.
 */
class TitleDocuments
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly TitlePages $pages,
        private readonly ViewingService $viewing,
        private readonly ListService $lists,
        private readonly MediaDetails $media,
        private readonly Artwork $artwork,
        private readonly ApiPresenter $presenter,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function details(Actor $actor, int $profileId, int $titleId): ?array
    {
        [$title, $top] = $this->find($actor, $titleId);

        if ($title === null || $top === null) {
            return null;
        }

        return match ($title->kind) {
            TitleKind::Movie   => $this->movie($actor, $profileId, $title),
            TitleKind::Show    => $this->show($actor, $profileId, $title),
            TitleKind::Season  => $this->season($actor, $profileId, $title, $top),
            TitleKind::Episode => $this->episode($actor, $profileId, $title, $top),
        };
    }

    /**
     * The seasons of a show or the episodes of a season; nothing for a movie or episode.
     *
     * @return list<array<string, mixed>>|null
     */
    public function children(Actor $actor, int $profileId, int $titleId): ?array
    {
        [$title, $top] = $this->find($actor, $titleId);

        if ($title === null || $top === null) {
            return null;
        }

        return match ($title->kind) {
            TitleKind::Show   => $this->seasons($actor, $profileId, $title),
            TitleKind::Season => $this->episodes($actor, $profileId, $title, $top),
            default           => $this->catalog->filesOf($title) === [] ? null : [],
        };
    }

    /**
     * @return array{Title|null, Title|null} the title and the movie or show it belongs to
     */
    private function find(Actor $actor, int $titleId): array
    {
        $title = $this->catalog->find($actor, $titleId);

        return [$title, $title === null ? null : $this->catalog->top($title)];
    }

    /** @return array<string, mixed>|null */
    private function movie(Actor $actor, int $profileId, Title $movie): ?array
    {
        $page = $this->pages->movie($actor, $profileId, $movie);

        if ($page === null) {
            return null;
        }

        $collection = $page['collection'];

        return $this->about($page, $actor->userId, [
            'duration_ms' => $page['durationMs'],
            'resolution'  => $page['resolution'],
        ]) + [
            'collection' => $collection === null ? null : ['id' => $collection->id, 'name' => $collection->name],
            'enabled'    => $page['enabled'],
            'state'      => $this->own($page['state']),
        ] + $this->marks($profileId, $movie->id) + [
            'files' => array_map($this->file(...), $page['files']),
        ];
    }

    /** @return array<string, mixed>|null */
    private function show(Actor $actor, int $profileId, Title $show): ?array
    {
        $page = $this->pages->overview($actor, $profileId, $show);

        if ($page === null) {
            return null;
        }

        $next = $page['next'];

        return $this->about($page, $actor->userId) + [
            'enabled' => $page['enabled'],
            'state'   => $this->own($page['state']),
        ] + $this->marks($profileId, $show->id) + [
            'up_next' => $next === null ? null : [
                'title'         => $this->presenter->ref($next['title'], $show),
                'media_file_id' => $next['fileId'],
                'position_ms'   => $next['positionMs'],
                'kind'          => $next['kind'],
            ],
        ];
    }

    /**
     * What a movie and a show say about themselves.
     *
     * @param array<string, mixed> $page    of TitlePages
     * @param array<string, mixed> $measure what only a movie has
     *
     * @return array<string, mixed>
     */
    private function about(array $page, int $accountId, array $measure = []): array
    {
        $title  = $page['item'];
        $extras = $page['extras'] ?? [];
        $genres = [];

        foreach ($page['genres'] as $id => $name) {
            $genres[] = ['id' => $id, 'name' => $name];
        }

        return [
            'id'             => $title->id,
            'kind'           => $title->kind->value,
            'name'           => $title->name,
            'original_name'  => $title->originalName,
            'year'           => $title->releaseYear(),
            'release_date'   => $title->releaseDate,
            // In the language of the account, where TMDB has it.
            'overview'       => $extras['overview'] ?? $title->overview,
            'tagline'        => $extras['tagline'] ?? null,
            'rating'         => $title->rating,
            'content_rating' => $title->contentRating,
            // The age the rating stands for, which decides who sees the title (PRO-05).
            'min_age'        => $title->ratingAge,
        ] + $measure + [
            'poster'            => $this->presenter->image($page['poster'], $accountId),
            'backdrop'          => $this->presenter->image($page['backdrop'], $accountId),
            'logo'              => $this->presenter->image($page['logo'] ?? null, $accountId),
            'genres'            => $genres,
            'cast'              => array_map(fn (array $actor): array => [
                'id'        => $actor['id'],
                'name'      => $actor['name'],
                'character' => $actor['character'],
                'photo'     => $this->presenter->image($actor['photo'], $accountId),
            ], $page['actors']),
            'directors'         => $page['directors'],
            'status'            => $extras['status'] ?? null,
            'network'           => $extras['network'] ?? null,
            'next_air_date'     => $extras['nextAirDate'] ?? null,
            'original_language' => $extras['originalLanguage'] ?? null,
            'origin_country'    => $extras['originCountry'] ?? null,
            'imdb_id'           => $extras['imdbId'] ?? null,
            'trailer_url'       => ($extras['trailerKey'] ?? null) === null ? null : 'https://www.youtube.com/watch?v=' . $extras['trailerKey'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function season(Actor $actor, int $profileId, Title $season, Title $show): ?array
    {
        $found = $this->pages->episodes($actor, $profileId, $show, (int) $season->seasonNumber);

        if ($found === null) {
            return null;
        }

        return [
            'id'            => $season->id,
            'kind'          => $season->kind->value,
            'season_number' => $season->seasonNumber,
            'show'          => $this->showOf($show),
            'enabled'       => $found['enabled'],
            'state'         => $this->own($this->viewing->state($actor, $profileId, $season->id)),
        ];
    }

    /** @return array<string, mixed>|null */
    private function episode(Actor $actor, int $profileId, Title $episode, Title $show): ?array
    {
        $files = $this->catalog->filesOf($episode);

        if ($files === []) {
            return null;
        }

        $state = $this->viewing->state($actor, $profileId, $episode->id);
        $still = $this->artwork->urls([$episode->id], Artwork::STILL)[$episode->id] ?? null;

        return [
            'id'             => $episode->id,
            'kind'           => $episode->kind->value,
            'name'           => $episode->name,
            'season_number'  => $episode->seasonNumber,
            'episode_number' => $episode->episodeNumber,
            'show'           => $this->showOf($show),
            'overview'       => $episode->overview,
            'release_date'   => $episode->releaseDate,
            'duration_ms'    => $state['duration_ms'] ?? $files[0]->file->durationMs ?? $episode->runtimeMs,
            'still'          => $this->presenter->image($still, $actor->userId),
            'enabled'        => $this->catalog->contexts($actor, [$episode->id])[$episode->id]->enabled,
            'state'          => $this->own($state),
            'files'          => array_map($this->file(...), $files),
        ];
    }

    /** @return list<array<string, mixed>>|null */
    private function seasons(Actor $actor, int $profileId, Title $show): ?array
    {
        // Those with files, specials last.
        $numbers = array_keys($this->catalog->seasonsOf($show));

        if ($numbers === []) {
            return null;
        }

        $ids    = $this->catalog->seasonIds($show);
        $states = $this->viewing->seasonStates($actor, $profileId, $show->id);

        return array_map(static fn (int $number): array => [
            'id'            => $ids[$number],
            'kind'          => TitleKind::Season->value,
            'season_number' => $number,
        ] + $states[$number], $numbers);
    }

    /** @return list<array<string, mixed>>|null */
    private function episodes(Actor $actor, int $profileId, Title $season, Title $show): ?array
    {
        $found = $this->pages->episodes($actor, $profileId, $show, (int) $season->seasonNumber);

        if ($found === null) {
            return null;
        }

        return array_map(function (array $row) use ($found, $actor): array {
            ['episode' => $episode, 'files' => $files] = $row;

            $own    = $found['progress'][$episode->id] ?? null;
            $fileId = $found['play'][$episode->id] ?? null;
            $main   = $files[0];

            foreach ($files as $entry) {
                if ($entry->file->id === $fileId) {
                    $main = $entry;
                }
            }

            return [
                'id'             => $episode->id,
                'kind'           => $episode->kind->value,
                'name'           => $found['translated'][$episode->id]['name'] ?? $episode->name,
                'season_number'  => $episode->seasonNumber,
                'episode_number' => $episode->episodeNumber,
                'overview'       => $found['translated'][$episode->id]['overview'] ?? $episode->overview,
                'duration_ms'    => $main->file->durationMs ?? $episode->runtimeMs,
                'still'          => $this->presenter->image($found['stills'][$episode->id] ?? null, $actor->userId),
                'state'          => ($own->state ?? WatchState::Unwatched)->value,
                'position_ms'    => $own?->resumePositionMs() ?? 0,
                'media_file_id'  => $fileId,
            ];
        }, $found['episodes']);
    }

    /**
     * A state as ViewingService gives it, without the id the document already has.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private function own(array $state): array
    {
        unset($state['title_id']);

        return $state;
    }

    /** @return array{favorite: bool, watchlist: bool} */
    private function marks(int $profileId, int $titleId): array
    {
        return [
            'favorite'  => $this->lists->has($profileId, ProfileList::Favorites, $titleId),
            'watchlist' => $this->lists->has($profileId, ProfileList::Watchlist, $titleId),
        ];
    }

    /** @return array{id: int, name: string, year: int|null} */
    private function showOf(Title $show): array
    {
        return ['id' => $show->id, 'name' => $show->name, 'year' => $show->releaseYear()];
    }

    /**
     * A file and its tracks, never where it is.
     *
     * @return array<string, mixed>
     */
    private function file(TitleFile $entry): array
    {
        $number = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
        $video  = null;
        $audio  = [];

        foreach ($this->media->streams($entry->file->id) as $stream) {
            if ($stream['kind'] === 'video') {
                $video ??= [
                    'codec'      => $stream['codec'],
                    'width'      => $number($stream['width']),
                    'height'     => $number($stream['height']),
                    'hdr_format' => $stream['hdr_format'],
                ];
            } elseif ($stream['kind'] === 'audio') {
                $audio[] = [
                    'index'    => (int) $stream['stream_index'],
                    'codec'    => $stream['codec'],
                    'channels' => $number($stream['channels']),
                    'language' => $stream['language'],
                    'label'    => $stream['label'],
                    'default'  => (bool) $stream['is_default'],
                ];
            }
        }

        return [
            'id'          => $entry->file->id,
            'name'        => $entry->file->name,
            'status'      => $entry->file->status,
            'duration_ms' => $entry->file->durationMs,
            'part'        => $entry->part,
            'version'     => $entry->version,
            'video'       => $video,
            'audio'       => $audio,
            'subtitles'   => array_map(static fn (array $row): array => [
                'id'       => (int) $row['id'],
                'language' => $row['language'],
                'forced'   => (bool) $row['is_forced'],
                'sdh'      => (bool) $row['is_sdh'],
                'format'   => $row['format'],
            ], $this->media->subtitles($entry->file->id)),
        ];
    }
}
