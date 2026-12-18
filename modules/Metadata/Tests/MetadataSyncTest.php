<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Job;
use Modules\Jobs\Services\Worker;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchMetadataJob;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Looking up what was scanned (T4.1 to T4.3): matches are stored, doubtful ones
 * wait for a person, and a TMDB problem leaves the catalog as it was.
 *
 * @internal
 */
final class MetadataSyncTest extends CatalogTestCase
{
    private FakeTmdb $tmdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    public function testACertainMatchIsStoredWithItsPictures(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');

        $this->catalogue($this->library());
        $media = $this->media->snapshot();

        $movie = $this->movie();
        $this->assertSame('Star Wars', $movie['name']);
        $this->assertSame('Star Wars', $movie['recognized_name']);
        $this->assertSame('matched', $movie['metadata_status']);
        $this->assertSame(11, (int) $movie['tmdb_id']);
        $this->assertSame('A farm boy leaves home.', $movie['overview']);
        $this->assertSame('1977-05-25', $movie['release_date']);
        $this->assertSame('PG', $movie['content_rating']);
        $this->assertNotNull($movie['metadata_fetched_at']);

        $match = $this->db->table('title_matches')->get()->getRowArray();
        $this->assertSame('matched', $match['status']);
        $this->assertEqualsWithDelta(1.0, (float) $match['confidence'], 0.001);
        $this->assertSame(2, $this->db->table('title_genres')->countAllResults());
        $this->assertSame(3, $this->db->table('credits')->countAllResults());

        $images = $this->db->table('images')->orderBy('kind')->get()->getResultArray();
        $this->assertSame(['backdrop', 'poster'], array_column($images, 'kind'));

        foreach ($images as $image) {
            $this->assertNotNull($image['fetched_at']);
            $this->assertFileExists($this->media->path . '/cache/' . $image['local_name']);
        }

        // The image server gets no credential.
        foreach ($this->tmdb->pictures->sent as $options) {
            $this->assertStringNotContainsString(FakeTmdb::TOKEN, implode("\n", $options[CURLOPT_HTTPHEADER]));
        }

        // Nothing under the media root is written (rule 1), and nothing is asked twice.
        $requests = $this->tmdb->api->paths;
        $this->lookUp();
        $this->assertSame($requests, $this->tmdb->api->paths);
        $root = fn (array $snapshot): array => array_filter(
            $snapshot,
            fn (string $path): bool => str_starts_with($path, $this->root),
            ARRAY_FILTER_USE_KEY,
        );
        $this->assertSame($root($media), $root($this->media->snapshot()));
    }

    /**
     * @return iterable<string, array{list<array{int, string, string}>, string, string|null}>
     */
    public static function doubtfulResults(): iterable
    {
        yield 'two fit equally' => [[[1, 'Open Road', '1999-01-01'], [2, 'Open Road', '1999-06-01']], 'review', 'ambiguous'];
        yield 'another year' => [[[1, 'Open Road', '1975-01-01']], 'review', 'year_mismatch'];
        yield 'another name' => [[[1, 'Open Water', '1999-01-01']], 'review', 'title_mismatch'];
        yield 'nothing found' => [[], 'none', null];
    }

    /**
     * @param list<array{int, string, string}> $found
     */
    #[DataProvider('doubtfulResults')]
    public function testADoubtfulMatchIsNeverApplied(array $found, string $state, ?string $reason): void
    {
        $this->file('movies/Open Road (1999).mkv');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page(
            ...array_map(static fn (array $r): array => Fixtures::searchMovie(...$r), $found),
        );

        $this->catalogue($this->library());

        $movie = $this->movie();
        $this->assertSame($state, $movie['metadata_status']);
        $this->assertNull($movie['tmdb_id']);
        $this->assertNull($movie['overview']);
        $this->assertSame('Open Road', $movie['name']);
        // Only the searches and the other names of the candidates: nothing of a doubtful record is kept.
        $this->assertSame(
            ['search/movie', ...array_map(static fn (array $r): string => 'movie/' . $r[0], $found)],
            array_values(array_unique($this->tmdb->api->paths)),
        );

        foreach ($this->tmdb->api->sent as $request) {
            $this->assertStringNotContainsString('credits', (string) $request[CURLOPT_URL]);
        }

        $this->assertSame(0, $this->db->table('images')->countAllResults());
        $this->assertSame([], $this->tmdb->pictures->paths);

        $items = service('reviewQueue')->items();
        $this->assertCount(1, $items);
        $this->assertSame(1, service('reviewQueue')->count());
        $this->assertSame($reason, $items[0]->reason);
        $this->assertCount(count($found), $items[0]->candidates);

        // It waits for a person instead of being asked about again.
        $requests = count($this->tmdb->api->paths);
        $this->lookUp();
        $this->assertCount($requests, $this->tmdb->api->paths);
    }

    public function testTwoTitlesDoNotBecomeTheSameRecord(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->file('movies/Star Wars.mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        // Without a year an exact name scores 0.9, which is enough by default.
        config(Metadata::class)->autoMatchScore = 0.9;

        $this->catalogue($this->library());

        $rows = $this->db->table('titles')->orderBy('year IS NULL, year', '', false)->get()->getResultArray();
        $this->assertSame(['matched', 'review'], array_column($rows, 'metadata_status'));
        $this->assertSame('duplicate', service('reviewQueue')->items()[0]->reason);
    }

    public function testAnOutageLeavesTheCatalogUsableAndTheWorkWaiting(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->down = true;
        $library               = $this->library();

        $this->scan($library);
        $this->drain();
        $job = $this->fetchJob();

        // Linked and listed as ever (MET-06).
        $this->assertSame(['Star Wars (1977)' => ['Star Wars (1977).mkv #1']], $this->titles());
        $this->assertSame('pending', $this->movie()['metadata_status']);
        $this->assertSame('queued', $job['status']);
        $this->assertSame(0, (int) $job['attempts']);
        $this->assertGreaterThan(time() + 200, strtotime($job['available_at']));

        $this->tmdb->api->down = false;
        $this->makeDue();
        $this->drain();

        $this->assertSame('matched', $this->movie()['metadata_status']);
        $this->assertSame('done', $this->fetchJob()['status']);
    }

    public function testRateLimitingIsWaitedOutAsAsked(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->api->status  = 429;
        $this->tmdb->api->replyHeaders = ['Retry-After' => '1200'];

        $this->scan($this->library());
        $this->drain();

        $job = $this->fetchJob();
        $this->assertSame('queued', $job['status']);
        $this->assertEqualsWithDelta(time() + 1200, strtotime($job['available_at']), 60);
        $this->assertSame('pending', $this->movie()['metadata_status']);
        $this->assertCount(1, $this->tmdb->api->paths);
    }

    public function testARejectedTokenFailsTheJobAndChangesNothing(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->api->status = 401;

        $this->scan($this->library());
        $this->drain();

        $job = $this->fetchJob();
        $this->assertSame('failed', $job['status']);
        $this->assertStringNotContainsString(FakeTmdb::TOKEN, (string) $job['error']);
        $this->assertSame('pending', $this->movie()['metadata_status']);
    }

    public function testAnUnusableAnswerAboutOneTitleDoesNotStopTheOthers(): void
    {
        $this->file('movies/Open Road (1999).mkv');
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page(
            Fixtures::searchMovie(11, 'Star Wars', '1977-05-25'),
            Fixtures::searchMovie(12, 'Open Road', '1999-01-01'),
        );
        // Movie 12 has no details.

        $this->catalogue($this->library());

        $states = array_column($this->db->table('titles')->get()->getResultArray(), 'metadata_status', 'recognized_name');
        $this->assertSame('failed', $states['Open Road']);
        $this->assertSame('matched', $states['Star Wars']);
    }

    public function testWithoutATokenNothingIsAsked(): void
    {
        config(Metadata::class)->tmdbToken = '';
        $this->file('movies/Star Wars (1977).mkv');

        $this->catalogue($this->library());

        $this->assertSame(0, $this->db->table('jobs')->where('type', FetchMetadataJob::TYPE)->countAllResults());
        $this->assertSame([], $this->tmdb->api->paths);
        $this->assertSame('pending', $this->movie()['metadata_status']);
    }

    public function testEpisodesGetTheirMetadataAlsoWhenTheyArriveLater(): void
    {
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page([
            'id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0,
        ]);
        $this->tmdb->api->routes['tv/1399']          = Fixtures::show();
        $this->tmdb->api->routes['tv/1399/season/1'] = [
            'id' => 3624, 'season_number' => 1, 'name' => 'Season 1', 'air_date' => '2011-04-17',
            'overview' => 'Winter.', 'poster_path' => '/s1.jpg',
            'episodes' => [Fixtures::episode(1), Fixtures::episode(2)],
        ];

        foreach (['w500/poster.jpg', 'w500/s1.jpg', 'w300/still.jpg'] as $picture) {
            $this->tmdb->picture($picture);
        }

        $library = $this->shows();
        $this->catalogue($library);

        $this->assertSame('Episode 1', $this->episode(1)['name']);
        $this->assertSame('Winter.', $this->db->table('titles')->where('kind', 'season')->get()->getRowArray()['overview']);
        $kinds = array_column($this->db->table('images')->orderBy('kind')->get()->getResultArray(), 'kind');
        $this->assertSame(['poster', 'poster', 'still'], $kinds);

        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E02.mkv');
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E09.mkv');
        $this->catalogue($library);

        $this->assertSame('Episode 2', $this->episode(2)['name']);
        // TMDB has no ninth episode: it is not asked about again.
        $this->assertSame('', $this->episode(9)['name']);
        $requests = $this->tmdb->api->paths;
        $this->lookUp();
        $this->assertSame($requests, $this->tmdb->api->paths);
    }

    public function testASeasonTmdbDoesNotKnowIsAskedAboutOnce(): void
    {
        $this->file('tv/Game of Thrones (2011)/Season 7/Game of Thrones - S07E01.mkv');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page([
            'id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0,
        ]);
        $this->tmdb->api->routes['tv/1399'] = Fixtures::show();
        $this->tmdb->picture('w500/poster.jpg');

        $this->catalogue($this->shows());
        $this->lookUp();

        $this->assertCount(1, array_keys($this->tmdb->api->paths, 'tv/1399/season/7', true));
    }

    public function testARenamedFileLosesTheOldMetadataAndIsLookedUpAgain(): void
    {
        $this->file('movies/Star Wars (1977).mkv', 'the film');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $library = $this->library();
        $this->catalogue($library);
        $id = (int) $this->movie()['id'];

        rename($this->root . '/movies/Star Wars (1977).mkv', $this->root . '/movies/Open Road (1999).mkv');
        $this->tmdb->api->routes['search/movie'] = Fixtures::page();
        $this->catalogue($library);

        $movie = $this->movie();
        $this->assertSame($id, (int) $movie['id']);
        $this->assertSame('Open Road', $movie['name']);
        $this->assertSame('none', $movie['metadata_status']);
        $this->assertNull($movie['tmdb_id']);
        $this->assertNull($movie['overview']);
        $this->assertSame(0, $this->db->table('images')->countAllResults());
        $this->assertSame(0, $this->db->table('credits')->countAllResults());
    }

    public function testLockedFieldsAndManualChoicesAreKept(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->file('movies/Open Road (1999).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        config(Metadata::class)->tmdbToken = '';
        $this->catalogue($this->library());
        // As a manual correction will leave them (T4.5).
        $this->db->table('titles')->where('recognized_name', 'Star Wars')->update([
            'name' => 'My Own Name', 'tmdb_id' => 11, 'match_locked' => true, 'locked_fields' => '["name"]',
        ]);
        $this->db->table('titles')->where('recognized_name', 'Open Road')->update(['match_locked' => true]);

        config(Metadata::class)->tmdbToken = FakeTmdb::TOKEN;
        $this->lookUp();

        $rows = array_column($this->db->table('titles')->get()->getResultArray(), null, 'recognized_name');
        $this->assertSame('My Own Name', $rows['Star Wars']['name']);
        $this->assertSame('A farm boy leaves home.', $rows['Star Wars']['overview']);
        $this->assertSame('pending', $rows['Open Road']['metadata_status']);
        // A chosen record is fetched without searching.
        $this->assertSame(['movie/11'], $this->tmdb->api->paths);
    }

    public function testLostPicturesAreFetchedAgainAndLeftoverFilesRemoved(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $library = $this->library();
        $this->catalogue($library);
        $cache = $this->media->path . '/cache/';
        $names = array_column($this->db->table('images')->orderBy('id')->get()->getResultArray(), 'local_name');
        unlink($cache . $names[0]);

        $this->schedule();

        $this->assertFileExists($cache . $names[0]);

        $this->libraries->delete($library->id, deleteEntries: true);

        foreach ($names as $name) {
            touch($cache . $name, time() - 7200);
        }

        $this->schedule();

        $this->assertFileDoesNotExist($cache . $names[0]);
        $this->assertFileDoesNotExist($cache . $names[1]);
        $this->assertSame(0, $this->db->table('people')->countAllResults());
    }

    public function testSomethingThatIsNoPictureIsNotStored(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->pictures->routes['w500/poster11.jpg'] = '<svg onload="alert(1)"/>';

        $this->catalogue($this->library());

        $this->assertSame(['backdrop'], array_column($this->db->table('images')->get()->getResultArray(), 'kind'));
        $this->assertSame('matched', $this->movie()['metadata_status']);
    }

    /** Queues a lookup and runs it. */
    private function lookUp(): void
    {
        FetchRequest::push();
        $this->runJobs();
    }

    private function schedule(): void
    {
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        $this->runJobs();
    }

    /** Runs what is due, whatever comes of it. */
    private function drain(): void
    {
        $this->runJobsQuietly();
    }

    private function runJobsQuietly(): void
    {
        $worker = new Worker(service('jobQueue'), config(Jobs::class), $this->db);

        while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
            // Until nothing is due.
        }
    }

    private function makeDue(): void
    {
        $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET available_at = now() WHERE status = 'queued'");
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchJob(): array
    {
        $job = $this->db->table('jobs')->where('type', FetchMetadataJob::TYPE)->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertNotNull($job);

        return $job;
    }

    /**
     * @return array<string, mixed> the only movie
     */
    private function movie(): array
    {
        return $this->db->table('titles')->where('kind', 'movie')->get()->getRowArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function episode(int $number): array
    {
        return $this->db->table('titles')->where(['kind' => 'episode', 'episode_number' => $number])->get()->getRowArray();
    }
}
