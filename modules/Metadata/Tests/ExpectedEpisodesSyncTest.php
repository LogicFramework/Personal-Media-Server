<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use DateTimeImmutable;
use Modules\Catalog\Services\ExpectedShow;
use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Metadata\Jobs\FetchRequest;
use Modules\Metadata\Tests\Support\FakeTmdb;
use Modules\Metadata\Tests\Support\Fixtures;

/**
 * ADM-06: every episode TMDB lists for a show in the library is stored with its air date, and
 * asked for again only when something may have changed.
 *
 * @internal
 */
final class ExpectedEpisodesSyncTest extends CatalogTestCase
{
    private FakeTmdb $tmdb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmdb = new FakeTmdb($this->media->path . '/cache');
        $this->file('tv/Game of Thrones (2011)/Season 1/Game of Thrones - S01E01.mkv');
        $this->tmdb->api->routes['search/tv'] = Fixtures::page([
            'id' => 1399, 'name' => 'Game of Thrones', 'first_air_date' => '2011-04-17', 'popularity' => 5.0,
        ]);
        $this->tmdb->api->routes['tv/1399'] = Fixtures::show();
        $this->season(1, [['Winter', '2011-04-17'], ['Kingsroad', '2011-04-24'], ['Lord Snow', null]]);

        foreach (['w500/poster.jpg', 'w500/s1.jpg', 'w300/still.jpg'] as $picture) {
            $this->tmdb->picture($picture);
        }
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    /** @param list<array{string, string|null}> $episodes */
    private function season(int $number, array $episodes): void
    {
        $list = [];

        foreach ($episodes as $i => [$name, $date]) {
            $list[] = ['episode_number' => $i + 1, 'season_number' => $number, 'name' => $name, 'air_date' => $date] + Fixtures::episode($i + 1);
        }

        $this->tmdb->api->routes["tv/1399/season/{$number}"] = ['id' => 3624, 'season_number' => $number, 'name' => "Season {$number}", 'episodes' => $list];
    }

    /** @return list<array<string, mixed>> */
    private function stored(): array
    {
        return $this->db->table('expected_episodes')->orderBy('season_number')->orderBy('episode_number')->get()->getResultArray();
    }

    public function testEveryEpisodeTmdbListsIsStoredNotOnlyThoseWithAFile(): void
    {
        $this->catalogue($this->shows());

        $rows = $this->stored();
        $this->assertSame(['Winter', 'Kingsroad', 'Lord Snow'], array_column($rows, 'name'));
        $this->assertSame(['2011-04-17', '2011-04-24', null], array_column($rows, 'air_date'));
        $this->assertSame([1], array_unique(array_map(static fn (array $r): int => (int) $r['season_number'], $rows)));

        $report = service('expectedEpisodes')->report(new DateTimeImmutable('2026-12-05'));
        $this->assertSame(['Kingsroad'], array_map(static fn ($e): string => $e->name, $report[0]->missing));
        $this->assertSame(1, $report[0]->coming);
    }

    public function testTheSpecialsAreNotAskedFor(): void
    {
        $this->catalogue($this->shows());

        $this->assertNotContains('tv/1399/season/0', $this->tmdb->api->paths);
    }

    public function testNothingIsAskedAgainBeforeItsTurn(): void
    {
        $this->catalogue($this->shows());
        $asked = $this->tmdb->api->paths;

        FetchRequest::push();
        $this->runJobs();

        $this->assertSame($asked, $this->tmdb->api->paths);
    }

    public function testAFinishedSeasonIsAskedAgainOnlyWhenItsNumberOfEpisodesChanged(): void
    {
        $this->catalogue($this->shows());
        // Season 2 appears, and season 1 got an episode it did not have.
        $show                                = Fixtures::show();
        $show['seasons'][]                   = ['id' => 3625, 'season_number' => 2, 'name' => 'Season 2', 'air_date' => '2012-04-01', 'overview' => '', 'poster_path' => null, 'episode_count' => 1, 'vote_average' => 0];
        $show['seasons'][1]['episode_count'] = 3;
        $this->tmdb->api->routes['tv/1399']  = $show;
        $this->season(2, [['Premiere', '2012-04-01']]);
        $this->db->table('expected_shows')->update(['next_check_at' => '2000-01-01 00:00:00']);
        $before = count(array_keys($this->tmdb->api->paths, 'tv/1399/season/1', true));

        FetchRequest::push();
        $this->runJobs();

        $this->assertSame(['Premiere'], array_column(array_filter($this->stored(), static fn (array $r): bool => (int) $r['season_number'] === 2), 'name'));
        // Season 1 is not the newest any more and its number of episodes is what was stored.
        $this->assertSame($before, count(array_keys($this->tmdb->api->paths, 'tv/1399/season/1', true)));
    }

    public function testAnEpisodeTmdbRemovedIsForgotten(): void
    {
        $this->catalogue($this->shows());
        $this->season(1, [['Winter', '2011-04-17']]);
        $show                                = Fixtures::show();
        $show['seasons'][1]['episode_count'] = 1;
        $this->tmdb->api->routes['tv/1399']  = $show;
        $this->db->table('expected_shows')->update(['next_check_at' => '2000-01-01 00:00:00']);

        FetchRequest::push();
        $this->runJobs();

        $this->assertSame(['Winter'], array_column($this->stored(), 'name'));
    }

    public function testAShowTmdbNoLongerKnowsIsKeptAndAskedAgainLater(): void
    {
        $this->catalogue($this->shows());
        unset($this->tmdb->api->routes['tv/1399']);
        $this->db->table('expected_shows')->update(['next_check_at' => '2000-01-01 00:00:00']);

        FetchRequest::push();
        $this->runJobs();

        $this->assertCount(3, $this->stored());
        $due = service('expectedEpisodes')->due(10);
        $this->assertSame([], $due);
        $this->assertInstanceOf(ExpectedShow::class, service('expectedEpisodes')->due(10, new DateTimeImmutable('+40 days'))[0]);
    }
}
