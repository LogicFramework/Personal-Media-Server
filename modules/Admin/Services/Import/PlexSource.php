<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;

/**
 * Plex Media Server (ADM-10). The server answers with the watch state of the account whose token
 * is used; the other accounts of a Plex Home need their own tokens from plex.tv, so only that one
 * account is offered. Read: `GET /` for its name, `GET /library/sections`, then per movie section
 * `/library/sections/{id}/all?type=1` and per show section `type=2` (shows, for their ids) and
 * `type=4` (episodes), with `includeGuids=1`, paged with `X-Plex-Container-Start` and
 * `X-Plex-Container-Size`. `viewCount`, `viewOffset` (ms), `lastViewedAt` (Unix seconds),
 * `duration` (ms), `Guid[].id` (`tmdb://`, `imdb://`, `tvdb://`), `grandparentRatingKey`,
 * `parentIndex`, `index`. The token goes in the `X-Plex-Token` header, never in the address. Not
 * tried against a running server **(validate)**.
 */
final class PlexSource implements WatchSource
{
    public const PAGE = 200;

    public const OWNER = 'token';

    private const MAX_PAGES = 5000;

    public function __construct(
        private readonly SourceHttp $http,
        private readonly string $url,
        private readonly string $token,
    ) {
    }

    public function users(): array
    {
        $root = $this->container($this->http->json($this->url, '/', [], $this->headers()));
        $name = trim((string) ($root['myPlexUsername'] ?? '')) ?: trim((string) ($root['friendlyName'] ?? '')) ?: 'Plex';

        return [['id' => self::OWNER, 'name' => mb_substr($name, 0, 100)]];
    }

    public function items(string $userId, Closure $tick): Generator
    {
        $sections = $this->container($this->http->json($this->url, '/library/sections', [], $this->headers()))['Directory'] ?? [];

        foreach (is_array($sections) ? $sections : [] as $section) {
            $key  = is_array($section) ? (string) ($section['key'] ?? '') : '';
            $type = is_array($section) ? (string) ($section['type'] ?? '') : '';

            if (preg_match('/^\d{1,10}$/D', $key) !== 1) {
                continue;
            }

            if ($type === 'movie') {
                foreach ($this->pages($key, 1, $tick) as $movie) {
                    if (($item = $this->item('movie', $movie, (string) ($movie['title'] ?? ''), self::year($movie), self::guids($movie))) !== null) {
                        yield $item;
                    }
                }
            } elseif ($type === 'show') {
                $shows = [];

                foreach ($this->pages($key, 2, $tick) as $show) {
                    $shows[(string) ($show['ratingKey'] ?? '')] = $show;
                }

                foreach ($this->pages($key, 4, $tick) as $episode) {
                    if (! isset($episode['parentIndex'], $episode['index'])) {
                        continue;
                    }

                    $show = $shows[(string) ($episode['grandparentRatingKey'] ?? '')] ?? ['title' => (string) ($episode['grandparentTitle'] ?? '')];
                    $item = $this->item('episode', $episode, (string) ($show['title'] ?? ''), self::year($show), self::guids($show), (int) $episode['parentIndex'], (int) $episode['index']);

                    if ($item !== null) {
                        yield $item;
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed>                       $entry
     * @param array{tmdb?: int, imdb?: string, tvdb?: int} $ids
     */
    private function item(string $kind, array $entry, string $name, ?int $year, array $ids, ?int $season = null, ?int $episode = null): ?SourceItem
    {
        $views    = max(0, (int) ($entry['viewCount'] ?? 0));
        $position = max(0, (int) ($entry['viewOffset'] ?? 0));

        if ($views === 0 && $position === 0) {
            return null;
        }

        $duration = (int) ($entry['duration'] ?? 0);
        $seen     = (int) ($entry['lastViewedAt'] ?? 0);

        return new SourceItem(
            $kind,
            $name,
            $year,
            $ids,
            // A started rewatch keeps viewCount: the title stays watched, as it would here.
            $views > 0,
            $views > 0 ? 0 : $position,
            $duration > 0 ? $duration : null,
            $seen > 0 ? (new DateTimeImmutable('@' . $seen))->setTimezone(new DateTimeZone('UTC')) : null,
            $views,
            $season,
            $episode,
        );
    }

    /** @return Generator<int, array<string, mixed>> */
    private function pages(string $section, int $type, Closure $tick): Generator
    {
        for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++) {
            $tick();
            $answer = $this->container($this->http->json(
                $this->url,
                '/library/sections/' . $section . '/all',
                ['type' => $type, 'includeGuids' => 1],
                $this->headers() + ['X-Plex-Container-Start' => (string) $start, 'X-Plex-Container-Size' => (string) self::PAGE],
            ));
            $items = is_array($answer['Metadata'] ?? null) ? array_values(array_filter($answer['Metadata'], 'is_array')) : [];

            yield from $items;

            $start += count($items);

            if ($items === [] || $start >= (int) ($answer['totalSize'] ?? $answer['size'] ?? 0)) {
                return;
            }
        }
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private function container(array $answer): array
    {
        return is_array($answer['MediaContainer'] ?? null) ? $answer['MediaContainer'] : throw new ImportSourceException('invalid answer');
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Plex-Token' => $this->token];
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array{tmdb?: int, imdb?: string, tvdb?: int}
     */
    private static function guids(array $entry): array
    {
        $raw = [];

        foreach (is_array($entry['Guid'] ?? null) ? $entry['Guid'] : [] as $guid) {
            $id = is_array($guid) ? (string) ($guid['id'] ?? '') : '';

            if (preg_match('#^(tmdb|imdb|tvdb)://(.+)$#D', $id, $m) === 1) {
                $raw[$m[1]] ??= $m[2];
            }
        }

        return SourceItem::ids($raw);
    }

    /** @param array<string, mixed> $entry */
    private static function year(array $entry): ?int
    {
        return isset($entry['year']) && is_numeric($entry['year']) ? (int) $entry['year'] : null;
    }
}
