<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Admin\Jobs\WatchImportJob;
use Modules\Admin\Services\Import\SourceHttp;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;

/**
 * Importing watch history from Jellyfin, Emby and Plex (ADM-10) through the pages and the worker,
 * against fake servers that answer with the shapes of the real ones, paged. Ana sees her library;
 * Bob sees nothing.
 *
 * @internal
 */
final class WatchImportTest extends ActivityTestCase
{
    private const KEY = 'jf-SECRET-key-4711';

    /** Items per page the fake servers give, whatever was asked. */
    private const PAGE = 2;

    /** @var list<array{url: string, headers: array<string, string>}> */
    private array $requests = [];

    /** @var array<string, array{0: int, 1: string}> answers by path, for paths that must fail */
    private array $failing = [];

    /** @var array{matrix: int, heat: int, arrival: int, alien: int, short: int, lost: array<string, int>} */
    private array $titles;

    protected function setUp(): void
    {
        parent::setUp();

        $matrix  = $this->movie('The Matrix');
        $heat    = $this->movie('Heat');
        $arrival = $this->movie('Arrival');
        $alien   = $this->movie('Alien');
        $short   = $this->movie('Short One');
        $lost    = $this->show('Lost', ['1x1', '1x2']);

        foreach ([[$matrix, 603], [$arrival, 329865], [$alien, 348], [$short, 11]] as [$movie, $tmdb]) {
            $this->db->table('titles')->where('id', $movie['id'])->update(['tmdb_id' => $tmdb]);
        }

        // Heat is known by the IMDb number TMDB gave it, Lost by the TVDB number of its tvshow.nfo.
        $this->db->table('title_extras')->insert(['title_id' => $heat['id'], 'imdb_id' => 'tt0113277', 'fetched_at' => '2026-12-01 10:00:00']);
        $folder = service('libraries')->folders($this->films->id)[0];
        $this->db->table('media_nfo')->insert([
            'library_folder_id' => $folder->id, 'relative_path' => 'Lost/tvshow.nfo', 'size_bytes' => 10, 'modified_epoch' => 1,
            'kind'              => 'tvshow', 'tvdb_id' => 73739, 'read_at' => '2026-12-01 10:00:00',
        ]);
        $this->db->table('media_file_nfo')->insert(['media_file_id' => $lost['files']['1x1'], 'show_nfo_id' => (int) $this->db->insertID()]);

        $this->titles = ['matrix' => $matrix['id'], 'heat' => $heat['id'], 'arrival' => $arrival['id'], 'alien' => $alien['id'], 'short' => $short['id'], 'lost' => $lost['episodes']];

        Services::injectMock('importHttp', new SourceHttp(fn (string $url, array $headers): array => $this->answer($url, $headers)));

        // The scans of the new libraries wait, so that the worker below takes the import's jobs.
        $this->db->table('jobs')->update(['available_at' => '2999-01-01 00:00:00']);
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['watchImports', 'watchImportRunner', 'titleFacts', 'catalogMetadata'] as $name) {
            Services::resetSingle($name);
        }
    }

    // --- the fake servers ---

    /**
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function answer(string $url, array $headers): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        $parts            = parse_url($url);
        $path             = (string) ($parts['path'] ?? '/');
        parse_str((string) ($parts['query'] ?? ''), $query);

        if (isset($this->failing[$path])) {
            return $this->failing[$path];
        }

        return str_starts_with($url, 'http://plex.test') ? $this->plex($path, $query, $headers) : $this->jellyfin($path, $query, $headers);
    }

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function jellyfin(string $path, array $query, array $headers): array
    {
        $emby = str_starts_with($path, '/emby');
        $path = $emby ? substr($path, 5) : $path;

        if (($emby ? ($headers['X-Emby-Token'] ?? '') : ($headers['Authorization'] ?? '')) !== ($emby ? self::KEY : 'MediaBrowser Token="' . self::KEY . '"')) {
            return [401, ''];
        }

        if ($path === '/Users') {
            return [200, json_encode([['Name' => 'anamaria', 'Id' => 'a1b2c3', 'HasPassword' => true], ['Name' => 'Kid', 'Id' => 'k9k9k9']], JSON_THROW_ON_ERROR)];
        }

        $user = $emby
            ? (preg_match('#^/Users/([^/]+)/Items$#', $path, $m) === 1 ? $m[1] : null)
            : ($path === '/Items' ? (string) ($query['userId'] ?? '') : null);

        if ($user === null) {
            return [404, ''];
        }

        $ticks = static fn (int $minutes): int => $minutes * 60 * 10_000_000;
        $movie = static fn (string $name, int $year, array $ids, array $data, int $runtime = 120): array => [
            'Name' => $name, 'Id' => md5($name), 'Type' => 'Movie', 'ProductionYear' => $year, 'ProviderIds' => $ids,
            'RunTimeTicks' => $ticks($runtime), 'UserData' => $data + ['PlaybackPositionTicks' => 0, 'PlayCount' => 0, 'Played' => false],
        ];
        $episode = static fn (int $season, int $number, array $data): array => [
            'Name' => "Episode {$number}", 'Id' => "e{$season}{$number}", 'Type' => 'Episode', 'SeriesId' => 'lost1', 'SeriesName' => 'Lost',
            'ParentIndexNumber' => $season, 'IndexNumber' => $number, 'ProviderIds' => ['Tvdb' => '127131'], 'RunTimeTicks' => $ticks(42),
            'UserData' => $data + ['PlaybackPositionTicks' => 0, 'PlayCount' => 0, 'Played' => false],
        ];
        $types = (string) ($query['IncludeItemTypes'] ?? '');

        $items = match (true) {
            $types === 'Series' => [['Name' => 'Lost', 'Id' => 'lost1', 'Type' => 'Series', 'ProductionYear' => 2004, 'ProviderIds' => ['Tvdb' => '73739', 'Imdb' => 'tt0411008']]],
            $user === 'k9k9k9' && ($query['Filters'] ?? '') === 'IsPlayed' => [$movie('The Matrix', 1999, ['Tmdb' => '603'], ['Played' => true, 'PlayCount' => 1, 'LastPlayedDate' => '2025-01-02T03:04:05.0000000Z'])],
            $user === 'k9k9k9' => [],
            ($query['Filters'] ?? '') === 'IsPlayed' => [
                $movie('The Matrix', 1999, ['Tmdb' => '603', 'Imdb' => 'tt0133093'], ['Played' => true, 'PlayCount' => 2, 'LastPlayedDate' => '2024-05-01T20:15:00.1234567Z']),
                $movie('Heat', 1995, ['Imdb' => 'tt0113277'], ['Played' => true, 'PlayCount' => 1, 'LastPlayedDate' => '2023-02-03T21:00:00Z']),
                $movie('Not Here', 1999, ['Tmdb' => '999999'], ['Played' => true, 'PlayCount' => 1]),
                $episode(1, 1, ['Played' => true, 'PlayCount' => 1, 'LastPlayedDate' => '2022-10-10T10:00:00Z']),
                $episode(1, 5, ['Played' => true, 'PlayCount' => 1, 'LastPlayedDate' => '2022-10-11T10:00:00Z']),
            ],
            default => [
                $movie('Arrival', 2016, ['Tmdb' => '329865'], ['PlaybackPositionTicks' => $ticks(30), 'LastPlayedDate' => '2025-06-01T18:00:00Z'], 116),
                $movie('Alien', 1979, ['Tmdb' => '348'], ['PlaybackPositionTicks' => $ticks(20), 'LastPlayedDate' => '2025-06-02T18:00:00Z']),
                $movie('Short One', 2010, ['Tmdb' => '11'], ['PlaybackPositionTicks' => 300_000_000, 'LastPlayedDate' => '2025-06-03T18:00:00Z']),
                $episode(1, 2, ['PlaybackPositionTicks' => $ticks(20), 'LastPlayedDate' => '2022-10-12T10:00:00Z']),
            ],
        };

        $start = (int) ($query['StartIndex'] ?? 0);

        return [200, json_encode(['Items' => array_slice($items, $start, self::PAGE), 'TotalRecordCount' => count($items), 'StartIndex' => $start], JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private function plex(string $path, array $query, array $headers): array
    {
        if (($headers['X-Plex-Token'] ?? '') !== self::KEY) {
            return [401, ''];
        }

        $container = static fn (array $values): array => [200, json_encode(['MediaContainer' => $values], JSON_THROW_ON_ERROR)];

        if ($path === '/') {
            return $container(['friendlyName' => 'Living room', 'myPlexUsername' => 'ana.plex']);
        }

        if ($path === '/library/sections') {
            return $container(['size' => 3, 'Directory' => [
                ['key' => '1', 'type' => 'movie', 'title' => 'Movies'],
                ['key' => '2', 'type' => 'show', 'title' => 'TV Shows'],
                ['key' => '3', 'type' => 'artist', 'title' => 'Music'],
            ]]);
        }

        $items = match ($path . '?' . ($query['type'] ?? '')) {
            '/library/sections/1/all?1' => [
                ['ratingKey' => '10', 'type' => 'movie', 'title' => 'The Matrix', 'year' => 1999, 'viewCount' => 3, 'lastViewedAt' => 1714594500, 'duration' => 8160000, 'Guid' => [['id' => 'imdb://tt0133093'], ['id' => 'tmdb://603'], ['id' => 'tvdb://169']]],
                ['ratingKey' => '11', 'type' => 'movie', 'title' => 'Unseen', 'year' => 2001, 'duration' => 6000000, 'Guid' => [['id' => 'tmdb://1']]],
                ['ratingKey' => '12', 'type' => 'movie', 'title' => 'Arrival', 'year' => 2016, 'viewOffset' => 1800000, 'lastViewedAt' => 1748800800, 'duration' => 6960000, 'Guid' => [['id' => 'tmdb://329865']]],
                ['ratingKey' => '13', 'type' => 'movie', 'title' => 'Heat', 'year' => 1995, 'viewOffset' => 6500000, 'lastViewedAt' => 1748800800, 'duration' => 10200000, 'Guid' => [['id' => 'imdb://tt0113277']]],
                ['ratingKey' => '14', 'type' => 'movie', 'title' => 'Plex Only', 'year' => 2003, 'viewCount' => 1, 'Guid' => [['id' => 'plex://movie/5d776']]],
            ],
            '/library/sections/2/all?2' => [['ratingKey' => '100', 'type' => 'show', 'title' => 'Lost', 'year' => 2004, 'Guid' => [['id' => 'tvdb://73739']]]],
            '/library/sections/2/all?4' => [
                ['ratingKey' => '101', 'type' => 'episode', 'grandparentRatingKey' => '100', 'grandparentTitle' => 'Lost', 'parentIndex' => 1, 'index' => 2, 'viewCount' => 1, 'lastViewedAt' => 1665568800, 'duration' => 2520000],
            ],
            default => null,
        };

        if ($items === null) {
            return [404, ''];
        }

        $start = (int) ($headers['X-Plex-Container-Start'] ?? 0);

        return $container(['size' => count(array_slice($items, $start, self::PAGE)), 'totalSize' => count($items), 'offset' => $start, 'Metadata' => array_slice($items, $start, self::PAGE)]);
    }

    // --- helpers ---

    /** @param array<string, mixed> $fields */
    private function confirmed(string $path, array $fields = []): TestResponse
    {
        return $this->submit($path, $fields + ['password' => self::PASSWORD]);
    }

    /** Runs every queued import job as the worker does; true when one failed for good. */
    private function work(): bool
    {
        $queue  = service('jobQueue');
        $failed = false;

        while (($job = $queue->reserve(['interactive', 'default'])) !== null) {
            $this->assertSame(WatchImportJob::TYPE, $job->type);

            try {
                (new WatchImportJob())->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
                $queue->complete($job);
            } catch (PermanentJobFailure $e) {
                $queue->fail($job, $e->getMessage(), true);
                $failed = true;
            }

            Services::resetSingle('watchImportRunner');
        }

        return $failed;
    }

    private function connect(string $source = 'jellyfin', string $url = 'http://jellyfin.test:8096'): int
    {
        $this->confirmed('admin/import', ['source' => $source, 'url' => $url, 'key' => self::KEY])->assertStatus(302);
        $id = (int) $this->db->table('watch_imports')->selectMax('id')->get()->getRow()->id;
        $this->assertGreaterThan(0, $id);
        $this->work();

        return $id;
    }

    /** @param array<string, int> $map source user id => account id */
    private function preview(int $id, array $map): array
    {
        $this->submit("admin/import/{$id}/preview", ['map' => array_map(strval(...), $map)])->assertStatus(302);
        $this->work();

        return service('watchImports')->find($id);
    }

    /** @return array<string, mixed> the row of one user in a report */
    private static function user(array $report, string $sourceId): array
    {
        foreach ($report['users'] as $user) {
            if ($user['source_id'] === $sourceId) {
                return $user;
            }
        }

        self::fail('No row for ' . $sourceId);
    }

    /** @return array<int, array<string, mixed>> Ana's progress by title id */
    private function anasProgress(): array
    {
        $rows = $this->db->table('playback_progress')->where('profile_id', $this->profiles[(int) $this->ana->id]->id)->get()->getResultArray();

        return array_column($rows, null, 'title_id');
    }

    // --- tests ---

    public function testMembersAreRefusedAndConnectingNeedsThePassword(): void
    {
        $this->watchAs($this->ana);
        $this->assertSame(403, $this->visit('admin/import')->response()->getStatusCode());
        $this->assertSame(403, $this->confirmed('admin/import', ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY])->response()->getStatusCode());

        $this->watchAs($this->admin);
        $this->submit('admin/import', ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY])->assertStatus(302);
        $this->assertSame(0, $this->db->table('watch_imports')->countAllResults());

        foreach ([['source' => 'kodi'], ['url' => 'ftp://jellyfin.test'], ['url' => 'http://user:pw@jellyfin.test'], ['url' => 'http://jellyfin.test/?api_key=x'], ['key' => ''], ['key' => 'two words']] as $bad) {
            $this->confirmed('admin/import', $bad + ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY])->assertStatus(302);
        }

        $this->assertSame(0, $this->db->table('watch_imports')->countAllResults());
        $this->assertSame([], $this->requests);
        $this->assertStringContainsString(lang('Admin.import.connect'), (string) $this->visit('admin/import')->response()->getBody());
    }

    public function testJellyfinUsersAreListedMappedPreviewedAndImported(): void
    {
        // Already here: Alien watched; the import must not move it back.
        service('watchProgress')->markWatched($this->actorOf($this->ana), $this->profiles[(int) $this->ana->id]->id, $this->titles['alien']);
        $this->watchAs($this->admin);

        $id  = $this->connect();
        $run = service('watchImports')->find($id);
        $this->assertSame('connected', $run['status']);
        $this->assertSame([['id' => 'a1b2c3', 'name' => 'anamaria'], ['id' => 'k9k9k9', 'name' => 'Kid']], $run['users']);
        $page = (string) $this->visit("admin/import/{$id}")->response()->getBody();
        $this->assertStringContainsString('name="map[k9k9k9]"', $page);
        $this->assertStringNotContainsString(self::KEY, $page);

        $before = $this->anasProgress();
        $run    = $this->preview($id, ['a1b2c3' => (int) $this->ana->id, 'k9k9k9' => (int) $this->bob->id]);
        $this->assertSame('previewed', $run['status']);
        $this->assertSame($before, $this->anasProgress(), 'A preview changes nothing.');

        $expected = ['read' => 9, 'movies' => 2, 'episodes' => 1, 'resumed' => 2, 'kept' => 1, 'too_short' => 1, 'hidden' => 0, 'unmatched' => 2];
        $this->assertSame($expected, array_intersect_key(self::user($run['preview'], 'a1b2c3'), $expected));
        // Bob may see none of Ana's library: nothing of the Kid's history is his.
        $this->assertSame(['movies' => 0, 'hidden' => 1], array_intersect_key(self::user($run['preview'], 'k9k9k9'), ['movies' => 0, 'hidden' => 0]));
        $this->assertSame(['Lost S01E05', 'Not Here (1999)'], $run['preview']['unmatched']);

        // Importing asks for the password again: a session without a recent confirmation is refused.
        $this->watchAs($this->admin);
        $this->submit("admin/import/{$id}/run")->assertStatus(302);
        $this->assertSame('previewed', service('watchImports')->find($id)['status']);
        $this->confirmed("admin/import/{$id}/run")->assertStatus(302);
        $this->work();

        $run = service('watchImports')->find($id);
        $this->assertSame('done', $run['status']);
        $this->assertFalse($run['has_key']);
        $this->assertSame($expected, array_intersect_key(self::user($run['result'], 'a1b2c3'), $expected));

        $progress = $this->anasProgress();
        $this->assertSame('watched', $progress[$this->titles['matrix']]['state']);
        $this->assertSame(2, (int) $progress[$this->titles['matrix']]['play_count']);
        $this->assertStringStartsWith('2024-05-01 20:15:00', (string) $progress[$this->titles['matrix']]['last_played_at']);
        $this->assertSame('watched', $progress[$this->titles['heat']]['state']);
        $this->assertSame('partial', $progress[$this->titles['arrival']]['state']);
        $this->assertSame(1_800_000, (int) $progress[$this->titles['arrival']]['position_ms']);
        $this->assertSame('watched', $progress[$this->titles['alien']]['state']);
        $this->assertArrayNotHasKey($this->titles['short'], $progress);
        $this->assertSame('watched', $progress[$this->titles['lost']['1x1']]['state']);
        $this->assertSame(1_200_000, (int) $progress[$this->titles['lost']['1x2']]['position_ms']);
        $this->assertSame(0, $this->db->table('playback_progress')->where('profile_id', $this->profiles[(int) $this->bob->id]->id)->countAllResults());
        $this->assertSame(0, $this->db->table('watch_history')->countAllResults(), 'Viewings on another server are not viewings here.');

        // The list of what was not found, as a file.
        $file = $this->visit("admin/import/{$id}/not-found");
        $file->assertStatus(200);
        $this->assertSame("Lost S01E05\nNot Here (1999)\n", (string) $file->response()->getBody());

        // The same import again changes nothing.
        $id    = $this->connect();
        $run   = $this->preview($id, ['a1b2c3' => (int) $this->ana->id]);
        $again = self::user($run['preview'], 'a1b2c3');
        $this->assertSame(['movies' => 0, 'episodes' => 0, 'resumed' => 0, 'kept' => 6], array_intersect_key($again, ['movies' => 0, 'episodes' => 0, 'resumed' => 0, 'kept' => 0]));
        $this->confirmed("admin/import/{$id}/run");
        $this->work();
        $this->assertSame($progress, $this->anasProgress());
    }

    public function testNewerProgressHereIsKept(): void
    {
        $profile = $this->profiles[(int) $this->ana->id]->id;
        // Ana played Arrival here after the other server last saw it.
        $this->db->table('playback_progress')->insert(['profile_id' => $profile, 'title_id' => $this->titles['arrival'], 'position_ms' => 300_000, 'duration_ms' => 6_960_000, 'state' => 'partial', 'play_count' => 0, 'last_played_at' => '2026-01-01 10:00:00']);
        $this->watchAs($this->admin);

        $id = $this->connect();
        $this->preview($id, ['a1b2c3' => (int) $this->ana->id]);
        $this->confirmed("admin/import/{$id}/run");
        $this->work();

        $row = $this->anasProgress()[$this->titles['arrival']];
        $this->assertSame(300_000, (int) $row['position_ms']);
        $this->assertStringStartsWith('2026-01-01 10:00:00', (string) $row['last_played_at']);
    }

    public function testEmbyIsAskedWithItsOwnRouteAndHeader(): void
    {
        $this->watchAs($this->admin);
        $id = $this->connect('emby', 'http://jellyfin.test:8096/emby');
        $this->preview($id, ['a1b2c3' => (int) $this->ana->id]);

        $this->assertSame('previewed', service('watchImports')->find($id)['status']);
        $this->assertContains('/emby/Users/a1b2c3/Items', array_map(static fn (array $r): string => (string) parse_url($r['url'], PHP_URL_PATH), $this->requests));
    }

    public function testPlexIsReadPagedWithTheTokenInAHeaderOnly(): void
    {
        $this->watchAs($this->admin);
        $id  = $this->connect('plex', 'http://plex.test:32400');
        $run = service('watchImports')->find($id);
        $this->assertSame([['id' => 'token', 'name' => 'ana.plex']], $run['users']);

        $run      = $this->preview($id, ['token' => (int) $this->ana->id]);
        // Heat stopped at 64 % and Arrival at 26 %: both resume; Unseen was neither played nor started.
        $expected = ['read' => 5, 'movies' => 1, 'episodes' => 1, 'resumed' => 2, 'too_short' => 0, 'unmatched' => 1];
        $this->assertSame($expected, array_intersect_key(self::user($run['preview'], 'token'), $expected));
        $this->assertSame(['Plex Only (2003)'], $run['preview']['unmatched']);

        $this->confirmed("admin/import/{$id}/run");
        $this->work();
        $progress = $this->anasProgress();
        $this->assertSame('watched', $progress[$this->titles['matrix']]['state']);
        $this->assertSame(3, (int) $progress[$this->titles['matrix']]['play_count']);
        $this->assertSame('watched', $progress[$this->titles['lost']['1x2']]['state']);
        $this->assertSame(6_500_000, (int) $progress[$this->titles['heat']]['position_ms']);

        // Paged: the movie section took three requests of two.
        $starts = [];

        foreach ($this->requests as $request) {
            $this->assertSame(self::KEY, $request['headers']['X-Plex-Token']);
            $this->assertStringNotContainsString(self::KEY, $request['url']);
            $this->assertStringNotContainsStringIgnoringCase('token', (string) parse_url($request['url'], PHP_URL_QUERY));

            if (str_contains($request['url'], '/library/sections/1/all')) {
                $starts[] = $request['headers']['X-Plex-Container-Start'];
            }
        }

        // Read once for the preview and once for the import.
        $this->assertSame(['0', '2', '4', '0', '2', '4'], $starts);
    }

    public function testTheKeyIsSealedNeverStoredOrLoggedPlainAndForgottenAtTheEnd(): void
    {
        $this->watchAs($this->admin);
        $id  = $this->connect();
        $row = $this->db->table('watch_imports')->where('id', $id)->get()->getRowArray();
        $this->assertNotNull($row['secret']);
        $this->assertStringNotContainsString(self::KEY, (string) $row['secret']);
        $this->assertStringNotContainsString('jellyfin.test:8096/', (string) $row['secret']);

        $this->preview($id, ['a1b2c3' => (int) $this->ana->id]);
        $this->confirmed("admin/import/{$id}/run");
        $this->work();

        foreach ($this->db->table('jobs')->where('type', WatchImportJob::TYPE)->get()->getResultArray() as $job) {
            $this->assertSame(['run', 'step'], array_keys(json_decode((string) $job['payload'], true)));
            $this->assertStringNotContainsString(self::KEY, json_encode($job, JSON_THROW_ON_ERROR));
        }

        $audit = $this->db->table('audit_events')->like('event', 'import.', 'after')->orderBy('id')->get()->getResultArray();
        $this->assertSame(['import.connect', 'import.started', 'import.finished'], array_column($audit, 'event'));
        $this->assertStringNotContainsString(self::KEY, json_encode($audit, JSON_THROW_ON_ERROR));
        $this->assertSame(['run' => $id, 'source' => 'jellyfin', 'movies' => 2, 'episodes' => 1, 'resumed' => 3, 'kept' => 0, 'unmatched' => 2], json_decode((string) $audit[1]['context'], true));
        $this->assertNull($this->db->table('watch_imports')->where('id', $id)->get()->getRowArray()['secret']);
    }

    public function testAFailureSaysOnlyTheStatusAndForgetsTheKey(): void
    {
        $this->failing['/Users'] = [401, '{"error":"bad key ' . self::KEY . '"}'];
        $this->watchAs($this->admin);

        $this->confirmed('admin/import', ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY]);
        $this->assertTrue($this->work());

        $run = $this->db->table('watch_imports')->get()->getRowArray();
        $this->assertSame('failed', $run['status']);
        $this->assertSame('HTTP 401', $run['error']);
        $this->assertNull($run['secret']);
        $job = $this->db->table('jobs')->where('type', WatchImportJob::TYPE)->get()->getRowArray();
        $this->assertSame('HTTP 401', $job['error']);
        $page = (string) $this->visit('admin/import/' . $run['id'])->response()->getBody();
        $this->assertStringContainsString('HTTP 401', $page);
        $this->assertStringNotContainsString(self::KEY, $page);
    }

    public function testAnUnreachableServerAndACancelledRunKeepNoKey(): void
    {
        Services::injectMock('importHttp', new SourceHttp(static function (): array {
            throw new \RuntimeException('Could not resolve host: jellyfin.test');
        }));
        $this->watchAs($this->admin);
        $this->confirmed('admin/import', ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY]);
        $this->work();
        $this->assertSame(['status' => 'failed', 'error' => 'unreachable', 'secret' => null], $this->db->table('watch_imports')->select('status, error, secret')->get()->getRowArray());

        // Cancelled before the worker read anything: the key goes at once, and the job finds nothing to read with.
        $this->confirmed('admin/import', ['source' => 'jellyfin', 'url' => 'http://jellyfin.test:8096', 'key' => self::KEY]);
        $id = (int) $this->db->table('watch_imports')->selectMax('id')->get()->getRow()->id;
        $this->submit("admin/import/{$id}/cancel")->assertStatus(302);
        $this->work();
        $this->assertSame(['status' => 'cancelled', 'secret' => null], $this->db->table('watch_imports')->select('status, secret')->where('id', $id)->get()->getRowArray());
    }

    public function testAKeyIsForgottenAnHourAfterTheLastStep(): void
    {
        $this->watchAs($this->admin);
        $id = $this->connect();
        $this->travel(61 * 60);

        $this->assertSame(1, service('watchImports')->expire());
        $this->assertSame(['status' => 'failed', 'error' => 'expired', 'secret' => null], $this->db->table('watch_imports')->select('status, error, secret')->where('id', $id)->get()->getRowArray());
    }
}
