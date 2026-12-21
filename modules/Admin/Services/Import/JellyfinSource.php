<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Throwable;

/**
 * Jellyfin and Emby (ADM-10), which share the item API. Read: the users (`GET /Users`), the
 * movies and episodes a user played (`Filters=IsPlayed`) and those to resume (`Filters=IsResumable`),
 * paged with `StartIndex` and `Limit`, with `ProviderIds` and `UserData` (`Played`,
 * `PlaybackPositionTicks` in 100 ns, `LastPlayedDate`, `PlayCount`), and the series for their
 * provider ids. Jellyfin is asked at `/Items?userId=` with `Authorization: MediaBrowser Token="…"`,
 * Emby at `/Users/{id}/Items` with `X-Emby-Token`. Field and route names follow the published API
 * as remembered, not tried against a running server **(validate)**.
 */
final class JellyfinSource implements WatchSource
{
    public const PAGE = 200;

    /** A guard against a server that never says it is done. */
    private const MAX_PAGES = 5000;

    private const FIELDS = 'ProviderIds,UserData,SeriesId,ParentIndexNumber,IndexNumber,IndexNumberEnd,RunTimeTicks,ProductionYear';

    public function __construct(
        private readonly SourceHttp $http,
        private readonly string $url,
        private readonly string $key,
        private readonly bool $emby = false,
    ) {
    }

    public function users(): array
    {
        $users = [];

        foreach ($this->http->json($this->url, '/Users', [], $this->headers()) as $user) {
            if (is_array($user) && is_string($user['Id'] ?? null) && $user['Id'] !== '') {
                $users[] = ['id' => $user['Id'], 'name' => mb_substr(trim((string) ($user['Name'] ?? '')), 0, 100)];
            }
        }

        return $users;
    }

    public function items(string $userId, Closure $tick): Generator
    {
        $series = null;

        foreach (['IsPlayed', 'IsResumable'] as $filter) {
            foreach ($this->pages($userId, ['IncludeItemTypes' => 'Movie,Episode', 'Filters' => $filter, 'Fields' => self::FIELDS], $tick) as $item) {
                $type     = (string) ($item['Type'] ?? '');
                $data     = is_array($item['UserData'] ?? null) ? $item['UserData'] : [];
                $played   = ($data['Played'] ?? false) === true;
                $position = self::ticksToMs($data['PlaybackPositionTicks'] ?? 0);
                $duration = self::ticksToMs($item['RunTimeTicks'] ?? 0);
                $common   = [
                    'played'       => $played,
                    'positionMs'   => $played ? 0 : $position,
                    'durationMs'   => $duration > 0 ? $duration : null,
                    'lastPlayedAt' => self::time($data['LastPlayedDate'] ?? null),
                    'playCount'    => max(0, (int) ($data['PlayCount'] ?? 0)),
                ];

                if ($type === 'Movie') {
                    yield new SourceItem(
                        'movie',
                        (string) ($item['Name'] ?? ''),
                        isset($item['ProductionYear']) ? (int) $item['ProductionYear'] : null,
                        SourceItem::ids(is_array($item['ProviderIds'] ?? null) ? $item['ProviderIds'] : []),
                        ...$common,
                    );
                } elseif ($type === 'Episode' && isset($item['ParentIndexNumber'], $item['IndexNumber'])) {
                    $series ??= $this->series($userId, $tick);
                    $show = $series[(string) ($item['SeriesId'] ?? '')] ?? ['name' => (string) ($item['SeriesName'] ?? ''), 'year' => null, 'ids' => []];

                    yield new SourceItem(
                        'episode',
                        $show['name'],
                        $show['year'],
                        $show['ids'],
                        ...$common,
                        season: (int) $item['ParentIndexNumber'],
                        episode: (int) $item['IndexNumber'],
                        lastEpisode: isset($item['IndexNumberEnd']) ? (int) $item['IndexNumberEnd'] : null,
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array{name: string, year: ?int, ids: array{tmdb?: int, imdb?: string, tvdb?: int}}> by series id
     */
    private function series(string $userId, Closure $tick): array
    {
        $series = [];

        foreach ($this->pages($userId, ['IncludeItemTypes' => 'Series', 'Fields' => 'ProviderIds,ProductionYear'], $tick) as $item) {
            if (is_string($item['Id'] ?? null)) {
                $series[$item['Id']] = [
                    'name' => (string) ($item['Name'] ?? ''),
                    'year' => isset($item['ProductionYear']) ? (int) $item['ProductionYear'] : null,
                    'ids'  => SourceItem::ids(is_array($item['ProviderIds'] ?? null) ? $item['ProviderIds'] : []),
                ];
            }
        }

        return $series;
    }

    /**
     * @param array<string, string> $query
     *
     * @return Generator<int, array<string, mixed>>
     */
    private function pages(string $userId, array $query, Closure $tick): Generator
    {
        [$path, $query] = $this->emby
            ? ['/Users/' . rawurlencode($userId) . '/Items', $query]
            : ['/Items', ['userId' => $userId] + $query];

        for ($page = 0, $start = 0; $page < self::MAX_PAGES; $page++) {
            $tick();
            $answer = $this->http->json($this->url, $path, $query + ['Recursive' => 'true', 'StartIndex' => $start, 'Limit' => self::PAGE], $this->headers());
            $items  = is_array($answer['Items'] ?? null) ? array_values(array_filter($answer['Items'], 'is_array')) : [];

            yield from $items;

            $start += count($items);

            if ($items === [] || $start >= (int) ($answer['TotalRecordCount'] ?? 0)) {
                return;
            }
        }
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return $this->emby
            ? ['X-Emby-Token' => $this->key]
            : ['Authorization' => 'MediaBrowser Token="' . $this->key . '"'];
    }

    private static function ticksToMs(mixed $ticks): int
    {
        return is_int($ticks) || is_float($ticks) ? max(0, (int) ($ticks / 10_000)) : 0;
    }

    /** ISO 8601 as .NET writes it, with up to seven decimals. */
    private static function time(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/D', $value, $m) !== 1) {
            return null;
        }

        try {
            $time = new DateTimeImmutable($m[1] . (($m[2] ?? '') === '' ? 'Z' : $m[2]));
        } catch (Throwable) {
            return null;
        }

        // Jellyfin writes 0001-01-01 for "never".
        return $time->getTimestamp() <= 0 ? null : $time->setTimezone(new DateTimeZone('UTC'));
    }
}
