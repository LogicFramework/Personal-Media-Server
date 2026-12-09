<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

use App\Database\Flag;
use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Profiles follow shows and see what is upcoming, new and missing (EXT-11, EXT-12).
 * Expected episodes come from the library's metadata and from the items sources
 * published; a refresh only adds or completes them, so a degraded or empty scan
 * removes nothing. Watch state is read from each profile's own progress.
 */
final class SeriesTracking
{
    /**
     * @param Closure(): DateTimeImmutable|null $clock
     */
    public function __construct(private readonly TrackingRepository $repository, private readonly ?Closure $clock = null)
    {
    }

    /**
     * @return int the series id
     *
     * @throws \InvalidArgumentException when the title is not a show or the name is unusable
     */
    public function follow(int $profileId, ?int $showTitleId, string $name = '', bool $includeSpecials = false): int
    {
        $series = $this->repository->series($showTitleId, $name);
        $this->repository->follow($profileId, $series, $includeSpecials);
        $this->refresh($series);

        return $series;
    }

    /** Changes whether specials count for a show the profile already follows. */
    public function includeSpecials(int $profileId, int $seriesId, bool $include): void
    {
        if ($this->repository->followOf($profileId, $seriesId) !== null) {
            $this->repository->follow($profileId, $seriesId, $include);
        }
    }

    public function unfollow(int $profileId, int $seriesId): void
    {
        $this->repository->unfollow($profileId, $seriesId);
    }

    /**
     * Matches new source items to followed shows and brings every followed show's expected
     * episodes up to date. Called after each scan and when a show is followed.
     */
    public function refreshAll(): void
    {
        $this->repository->matchItems();

        foreach ($this->repository->followedSeries() as $series) {
            $this->sync($series);
        }
    }

    public function refresh(int $seriesId): void
    {
        $this->repository->matchItems();
        $this->sync($seriesId);
    }

    /**
     * @return list<FollowView> every show the profile follows
     */
    public function overview(int $profileId): array
    {
        $views = [];

        foreach ($this->repository->follows($profileId) as $follow) {
            $views[] = $this->build($profileId, $follow['series_id'], $follow['name'], $follow['include_specials']);
        }

        return $views;
    }

    /**
     * The followed shows that have no show of the library (those are listed there already).
     *
     * @return list<array{id: int, name: string, poster: bool, year: ?int, overview: ?string}>
     */
    public function listed(int $profileId): array
    {
        $out = [];

        foreach ($this->repository->follows($profileId) as $follow) {
            $series = $this->repository->find((int) $follow['series_id']);

            if ($series !== null && $series['title_id'] === null) {
                $out[] = [
                    'id'       => (int) $follow['series_id'],
                    'name'     => (string) $series['name'],
                    'poster'   => ($series['poster_name'] ?? null) !== null,
                    'year'     => ($series['year'] ?? null) === null ? null : (int) $series['year'],
                    'overview' => ($series['overview'] ?? null) === null ? null : (string) $series['overview'],
                ];
            }
        }

        return $out;
    }

    public function view(int $profileId, int $seriesId): ?FollowView
    {
        $follow = $this->repository->followOf($profileId, $seriesId);
        $series = $this->repository->find($seriesId);

        return $follow === null || $series === null ? null : $this->build($profileId, $seriesId, (string) $series['name'], $follow['include_specials']);
    }

    private function sync(int $seriesId): void
    {
        $this->repository->attachLibraryShow($seriesId);
        $this->repository->syncFromLibrary($seriesId);
        $this->repository->syncFromItems($seriesId);
    }

    private function build(int $profileId, int $seriesId, string $name, bool $includeSpecials): FollowView
    {
        $now      = $this->clock === null ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : ($this->clock)();
        $rows     = $this->repository->episodes($seriesId);
        $titleIds = [];

        foreach ($rows as $row) {
            if ($row['title_id'] !== null) {
                $titleIds[] = (int) $row['title_id'];
            }
        }

        $progress  = $this->repository->progress($profileId, $titleIds);
        $watchedAt = [];
        $lines     = [];

        foreach ($rows as $row) {
            $titleId   = $row['title_id'] === null ? null : (int) $row['title_id'];
            $air       = $row['air_date'] === null ? null : new DateTimeImmutable((string) $row['air_date'] . ' 00:00:00', new DateTimeZone('UTC'));
            $published = $row['published_at'] === null ? null : new DateTimeImmutable((string) $row['published_at']);
            $state     = $titleId === null ? null : ($progress[$titleId] ?? null);
            $watch     = match ($state['state'] ?? null) {
                'watched' => EpisodeLine::WATCHED,
                'partial' => EpisodeLine::PARTIAL,
                default   => EpisodeLine::UNWATCHED,
            };

            if ($titleId !== null && $watch === EpisodeLine::WATCHED && ($state['at'] ?? null) !== null) {
                $watchedAt[$titleId] = new DateTimeImmutable((string) $state['at']);
            }

            $inLibrary = Flag::is($row['in_library']);
            $lines[]   = new EpisodeLine(
                (int) $row['season_number'],
                (int) $row['episode_number'],
                EpisodeStatus::of($inLibrary, $air, $published, $now),
                $watch,
                $published ?? $air,
                $titleId,
                $row['page_url'] === null ? null : (string) $row['page_url'],
            );
        }

        return EpisodeStatus::view($seriesId, $name, $lines, $watchedAt, $includeSpecials);
    }
}
