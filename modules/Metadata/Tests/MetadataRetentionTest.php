<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Library\Services\Library;
use Modules\Metadata\Jobs\ScheduleMetadataJob;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * Refresh and expiry (MET-04, T4.4). Time travel is done by making everything
 * stored look older, which moves the database's clock and PHP's alike.
 *
 * @internal
 */
final class MetadataRetentionTest extends CatalogTestCase
{
    /** Six months are never fewer days than this. */
    private const SIX_MONTHS = 181;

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

    public function testNothingFromTmdbRemainsAfterSixMonthsWithoutIt(): void
    {
        $this->everything();
        $files = $this->pictureFiles();
        $links = $this->db->table('title_files')->countAllResults();
        $this->assertNotSame([], $files);

        $this->tmdb->api->down      = true;
        $this->tmdb->pictures->down = true;

        // Day by day is not needed: nothing may survive any run after the limit.
        $this->age(160);
        $this->schedule();
        $this->assertSame('A farm boy leaves home.', $this->movie('Star Wars')['overview'], 'Kept while a refresh may still work.');

        $this->age(self::SIX_MONTHS - 160 - 1);
        $this->schedule();

        foreach (['genres', 'title_genres', 'people', 'credits', 'title_matches'] as $table) {
            $this->assertSame(0, $this->db->table($table)->countAllResults(), $table);
        }

        $this->assertSame(0, $this->db->table('images')->countAllResults());

        foreach ($files as $file) {
            $this->assertFileDoesNotExist($file);
        }

        foreach ($this->db->table('titles')->get()->getResultArray() as $title) {
            foreach (['original_name', 'release_date', 'runtime_ms', 'overview', 'rating', 'content_rating', 'tmdb_id', 'metadata_fetched_at'] as $column) {
                $this->assertNull($title[$column], "{$title['kind']} {$title['name']}: {$column}");
            }

            $this->assertSame($title['recognized_name'], $title['name']);
        }

        // The catalog itself is as it was.
        $this->assertSame($links, $this->db->table('title_files')->countAllResults());
        $this->assertSame('pending', $this->movie('Star Wars')['metadata_status']);
    }

    public function testWhatIsGettingOldIsFetchedAgain(): void
    {
        $this->everything();
        $this->age(160);
        $this->tmdb->api->routes['movie/11']['overview']                 = 'Newer words.';
        $this->tmdb->api->routes['tv/1399/season/1']['episodes'][0]['name'] = 'A Newer Name';
        $pictures = count($this->tmdb->pictures->paths);
        $files    = $this->pictureFiles();

        $this->schedule();

        $this->assertSame('Newer words.', $this->movie('Star Wars')['overview']);
        $this->assertSame('A Newer Name', $this->db->table('titles')->where('kind', 'episode')->get()->getRowArray()['name']);
        $this->assertGreaterThan($pictures, count($this->tmdb->pictures->paths));
        $this->assertSame($files, $this->pictureFiles());

        foreach (['titles' => 'metadata_fetched_at', 'images' => 'fetched_at', 'title_matches' => 'fetched_at', 'genres' => 'fetched_at', 'people' => 'fetched_at'] as $table => $column) {
            $old = $this->db->query(
                'SELECT count(*) AS n FROM ' . $this->db->prefixTable($table) . " WHERE {$column} < now() - interval '1 day'",
            )->getRowArray();
            $this->assertSame(0, (int) $old['n'], $table);
        }

        // A later run has nothing left to do.
        $requests = count($this->tmdb->api->paths);
        $this->schedule();
        $this->assertCount($requests, $this->tmdb->api->paths);
    }

    public function testOldSearchResultsAreAskedForAgain(): void
    {
        $this->everything();
        $searches = count(array_keys($this->tmdb->api->paths, 'search/movie', true));
        $this->age(160);

        $this->schedule();

        $this->assertGreaterThan($searches, count(array_keys($this->tmdb->api->paths, 'search/movie', true)));
        // Search still offers only another film.
        $this->assertSame('review', $this->movie('Unknown Film')['metadata_status']);
    }

    public function testWhatAPersonChoseOrWroteSurvivesExpiry(): void
    {
        $this->everything();
        $this->db->table('titles')->where('recognized_name', 'Star Wars')->update([
            'name' => 'My Own Name', 'overview' => 'My own words.', 'match_locked' => true, 'locked_fields' => '["name","overview"]',
        ]);
        $this->tmdb->api->down = true;
        $this->age(200);

        $this->schedule();

        $movie = $this->movie('Star Wars');
        $this->assertSame('My Own Name', $movie['name']);
        $this->assertSame('My own words.', $movie['overview']);
        $this->assertSame(11, (int) $movie['tmdb_id']);
        $this->assertNull($movie['release_date']);

        $this->tmdb->api->down = false;
        $this->makeDue();
        $this->schedule();

        $movie = $this->movie('Star Wars');
        $this->assertSame('My Own Name', $movie['name']);
        $this->assertSame('My own words.', $movie['overview']);
        $this->assertSame('1977-05-25', $movie['release_date']);
    }

    public function testARecordTmdbRemovedTakesItsDataWithIt(): void
    {
        $this->everything();
        unset($this->tmdb->api->routes['movie/11']);
        $this->tmdb->api->routes['search/movie'] = Fixtures::page();
        $this->age(160);

        $this->schedule();
        $this->schedule();

        $movie = $this->movie('Star Wars');
        $this->assertNull($movie['overview']);
        $this->assertNull($movie['tmdb_id']);
        $this->assertSame('none', $movie['metadata_status']);
        $this->assertSame(0, $this->db->table('images')->where('title_id', $movie['id'])->countAllResults());
    }

    public function testExpiryNeedsNoToken(): void
    {
        $this->everything();
        config(\Modules\Metadata\Config\Metadata::class)->tmdbToken = '';
        $this->age(200);

        $this->schedule();

        $this->assertNull($this->movie('Star Wars')['overview']);
        $this->assertSame(0, $this->db->table('images')->countAllResults());
    }

    /** A matched film with pictures, a film left for review, and a show with an episode. */
    private function everything(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->file('movies/Unknown Film (2001).mkv');
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page([
            'id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0,
        ]);
        $this->tmdb->api->routes['tv/1399']          = Fixtures::show();
        $this->tmdb->api->routes['tv/1399/season/1'] = [
            'id' => 3624, 'season_number' => 1, 'name' => 'Season 1', 'air_date' => '2011-04-17',
            'overview' => 'Winter.', 'poster_path' => '/s1.jpg', 'episodes' => [Fixtures::episode(1)],
        ];

        foreach (['w500/poster.jpg', 'w500/s1.jpg', 'w300/still.jpg'] as $picture) {
            $this->tmdb->picture($picture);
        }

        $movies = $this->library();
        $shows  = $this->shows();
        $this->catalogue($movies);
        $this->catalogue($shows);

        $this->assertSame('matched', $this->movie('Star Wars')['metadata_status']);
    }

    /** Makes everything the database holds look this many days older. */
    private function age(int $days): void
    {
        $columns = [
            'titles'        => ['metadata_fetched_at', 'metadata_attempted_at'],
            'title_matches' => ['fetched_at'],
            'genres'        => ['fetched_at'],
            'people'        => ['fetched_at'],
            'images'        => ['fetched_at', 'attempted_at'],
        ];

        foreach ($columns as $table => $names) {
            $set = implode(', ', array_map(static fn (string $c): string => "{$c} = {$c} - make_interval(days => {$days})", $names));
            $this->db->query('UPDATE ' . $this->db->prefixTable($table) . " SET {$set}");
        }

        $this->makeDue();
    }

    private function makeDue(): void
    {
        $this->db->query('UPDATE ' . $this->db->prefixTable('jobs') . " SET available_at = now() WHERE status = 'queued'");
    }

    private function schedule(): void
    {
        service('jobQueue')->push(ScheduleMetadataJob::TYPE);
        // A lookup that TMDB cannot answer is handed back, which is not a failure.
        $worker = new \Modules\Jobs\Services\Worker(service('jobQueue'), config(\Modules\Jobs\Config\Jobs::class), $this->db);

        while ($worker->runNext(['default'], static fn (): bool => false) !== null) {
            // Until nothing is due.
        }
    }

    /**
     * @return list<string>
     */
    private function pictureFiles(): array
    {
        $files = glob($this->media->path . '/cache/artwork/*/*') ?: [];
        sort($files);

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function movie(string $recognized): array
    {
        $row = $this->db->table('titles')->where(['kind' => 'movie', 'recognized_name' => $recognized])->get()->getRowArray();
        $this->assertNotNull($row);

        return $row;
    }
}
