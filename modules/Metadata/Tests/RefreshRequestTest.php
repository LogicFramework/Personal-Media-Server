<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * A refresh an administrator asks for: recent metadata is fetched again, once,
 * and stays visible meanwhile.
 *
 * @internal
 */
final class RefreshRequestTest extends CatalogTestCase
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

    public function testAMovieIsFetchedAgainOnce(): void
    {
        $this->file('movies/Star Wars (1977).mkv');
        $this->tmdb->movie(11, 'Star Wars', '1977-05-25');
        $this->catalogue($this->library());
        $id = (int) $this->row('movie')['id'];
        $this->tmdb->api->routes['movie/11']['overview'] = 'A new description.';

        // Nothing is asked about a recent title by itself.
        $this->lookUp();
        $this->assertSame('A farm boy leaves home.', $this->row('movie')['overview']);

        $this->assertTrue(service('catalogMetadata')->requestRefresh($id));
        // Still what it was, and still shown, until the answer is there.
        $this->assertSame('matched', $this->row('movie')['metadata_status']);
        $this->assertSame('A farm boy leaves home.', $this->row('movie')['overview']);
        $this->lookUp();

        $this->assertSame('A new description.', $this->row('movie')['overview']);
        $requests = $this->tmdb->api->paths;
        $this->lookUp();
        $this->assertSame($requests, $this->tmdb->api->paths);
    }

    public function testAShowIsFetchedAgainWithItsSeasons(): void
    {
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page([
            'id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0,
        ]);
        $this->tmdb->api->routes['tv/1399']          = Fixtures::show();
        $this->tmdb->api->routes['tv/1399/season/1'] = [
            'id' => 3624, 'season_number' => 1, 'name' => 'Season 1', 'air_date' => '2011-04-17',
            'overview' => 'Winter.', 'episodes' => [Fixtures::episode(1)],
        ];
        $this->tmdb->picture('w500/poster.jpg');
        $this->tmdb->picture('w300/still.jpg');
        $this->catalogue($this->shows());
        $this->tmdb->api->routes['tv/1399/season/1']['overview'] = 'Spring.';

        $this->assertTrue(service('catalogMetadata')->requestRefresh((int) $this->row('show')['id']));
        $this->lookUp();

        $this->assertSame('Spring.', $this->row('season')['overview']);
        $requests = $this->tmdb->api->paths;
        $this->lookUp();
        $this->assertSame($requests, $this->tmdb->api->paths);
    }

    public function testATitleKeptWithoutARecordIsLeftAlone(): void
    {
        $this->file('movies/Home Video.mkv');
        $this->catalogue($this->library());
        $id = (int) $this->row('movie')['id'];
        service('catalogCorrection')->withoutRecord($id);
        $before = $this->row('movie');

        $this->assertFalse(service('catalogMetadata')->requestRefresh($id));
        $this->assertSame($before, $this->row('movie'));
    }

    private function lookUp(): void
    {
        FetchRequest::push();
        $this->runJobs();
    }

    /**
     * @return array<string, mixed> the only title of a kind
     */
    private function row(string $kind): array
    {
        return $this->db->table('titles')->where('kind', $kind)->get()->getRowArray();
    }
}
