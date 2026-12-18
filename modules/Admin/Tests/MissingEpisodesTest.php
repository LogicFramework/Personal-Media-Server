<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use DateTimeImmutable;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Catalog\Repositories\TitleMetadataRepository;
use Modules\Catalog\Services\ExpectedEpisode;
use Modules\Catalog\Services\ExpectedShow;

/**
 * ADM-06: aired episodes without a file are listed for the administrator, who reads and changes nothing.
 *
 * @internal
 */
final class MissingEpisodesTest extends ActivityTestCase
{
    private const NOW = '2026-12-05 12:00:00';

    /**
     * @param array<int, list<array{int, string, string|null}>> $seasons episode number, name and air date, by season
     *
     * @return array{id: int, seasons: array<int, int>, episodes: array<string, int>, files: array<string, int>}
     */
    private function expecting(string $name, array $groups, array $seasons): array
    {
        $show = $this->show($name, $groups);
        $this->db->table('titles')->where('id', $show['id'])->update(['metadata_status' => 'matched', 'tmdb_id' => 1000 + $show['id']]);

        $fetched = [];

        foreach ($seasons as $number => $episodes) {
            $fetched[$number] = array_map(static fn (array $e): ExpectedEpisode => new ExpectedEpisode($number, $e[0], $e[1], $e[2]), $episodes);
        }

        $stored = service('expectedEpisodes')->store(new ExpectedShow($show['id'], 1000 + $show['id'], []), $fetched, array_keys($fetched), new DateTimeImmutable(self::NOW));
        $this->assertTrue($stored);

        return $show;
    }

    /** @return list<string> */
    private function missing(string $name): array
    {
        foreach (service('expectedEpisodes')->report(new DateTimeImmutable(self::NOW)) as $gaps) {
            if ($gaps->name === $name) {
                return array_map(static fn (ExpectedEpisode $e): string => sprintf('%dx%d', $e->season, $e->episode), $gaps->missing);
            }
        }

        return [];
    }

    public function testAnAiredEpisodeWithoutAFileIsMissingAndAFutureOneIsNot(): void
    {
        $this->expecting('Harbor Lights', ['1x1'], [1 => [
            [1, 'Pilot', '2026-11-01'],
            [2, 'Second', '2026-11-08'],
            [3, 'Third', '2026-12-05'],
            [4, 'Fourth', '2026-12-12'],
            [5, 'Fifth', null],
        ]]);

        $this->assertSame(['1x2', '1x3'], $this->missing('Harbor Lights'));

        $gaps = service('expectedEpisodes')->report(new DateTimeImmutable(self::NOW))[0];
        $this->assertSame('Fourth', $gaps->next->name ?? null);
        $this->assertSame('2026-12-12', $gaps->next->airDate ?? null);
        $this->assertSame(2, $gaps->coming);
    }

    public function testAFileThatIsGoneCountsAsMissingAgain(): void
    {
        $show = $this->expecting('Harbor Lights', ['1x1', '1x2'], [1 => [[1, 'Pilot', '2026-11-01'], [2, 'Second', '2026-11-08']]]);
        $this->assertSame([], $this->missing('Harbor Lights'));

        $this->db->table('media_files')->where('id', $show['files']['1x2'])->update(['status' => 'missing', 'missing_since' => '2026-12-05 11:00:00+00']);

        $this->assertSame(['1x2'], $this->missing('Harbor Lights'));
    }

    public function testSpecialsAndSeasonsNobodyHasAreLeftOut(): void
    {
        $this->expecting('Harbor Lights', ['2x1'], [
            0 => [[1, 'Behind the scenes', '2026-11-01']],
            1 => [[1, 'Old pilot', '2010-01-01']],
            2 => [[1, 'Here', '2026-11-01'], [2, 'Not here', '2026-11-08']],
            3 => [[1, 'New season', '2026-11-20']],
        ]);

        // Season 1 is old and has no file; season 3 only began; season 2 is the one in the library.
        $this->assertSame(['2x2', '3x1'], $this->missing('Harbor Lights'));
    }

    public function testAShowWithoutAnyFileOrOfAnotherIdentityIsNotReported(): void
    {
        $show = $this->expecting('Harbor Lights', ['1x1'], [1 => [[1, 'Pilot', '2026-11-01'], [2, 'Second', '2026-11-08']]]);
        $this->assertSame(['1x2'], $this->missing('Harbor Lights'));

        $this->db->table('media_files')->where('id', $show['files']['1x1'])->update(['status' => 'missing', 'missing_since' => '2026-12-05 11:00:00+00']);
        $this->assertSame([], $this->missing('Harbor Lights'));

        // A show that was matched to another TMDB entry meanwhile keeps what it had and takes nothing new.
        $this->db->table('titles')->where('id', $show['id'])->update(['tmdb_id' => 5]);
        $this->assertFalse(service('expectedEpisodes')->store(new ExpectedShow($show['id'], 1000 + $show['id'], []), [1 => [new ExpectedEpisode(1, 3, 'Third', '2026-11-15')]], [1]));
    }

    public function testAShowIsAskedAgainDailyWhileItAirsAndMonthlyOtherwise(): void
    {
        $now     = new DateTimeImmutable(self::NOW);
        $airing  = $this->expecting('Airing', ['1x1'], [1 => [[1, 'Pilot', '2026-12-01']]]);
        $over    = $this->expecting('Over', ['1x1'], [1 => [[1, 'Pilot', '2020-01-01']]]);
        $expects = service('expectedEpisodes');

        $this->assertSame([], $expects->due(10, $now));
        $this->assertSame([$airing['id']], array_map(static fn (ExpectedShow $s): int => $s->id, $expects->due(10, $now->modify('+2 days'))));
        $this->assertSame([$airing['id'], $over['id']], array_map(static fn (ExpectedShow $s): int => $s->id, $expects->due(10, $now->modify('+31 days'))));
        $this->assertSame([1 => 1], $expects->due(10, $now->modify('+31 days'))[0]->seasons);
    }

    public function testForgettingAShowDropsWhatWasStored(): void
    {
        $show = $this->expecting('Harbor Lights', ['1x1'], [1 => [[1, 'Pilot', '2026-11-01'], [2, 'Second', '2026-11-08']]]);

        (new TitleMetadataRepository($this->db))->forget($show['id']);

        $this->assertSame(0, $this->db->table('expected_episodes')->where('show_id', $show['id'])->countAllResults());
        $this->assertSame(0, $this->db->table('expected_shows')->where('show_id', $show['id'])->countAllResults());
    }

    public function testOnlyAdministratorsSeeThePageAndNothingIsChanged(): void
    {
        $this->expecting('Harbor Lights', ['1x1'], [1 => [[1, 'Pilot', '2020-01-01'], [2, 'Second', '2020-01-08']]]);
        $files = $this->db->table('media_files')->countAllResults();
        $titles = $this->db->table('titles')->countAllResults();

        $this->watchAs($this->ana);
        $this->assertSame(403, $this->visit('admin/episodes')->response()->getStatusCode());

        $this->watchAs($this->admin);
        $response = $this->visit('admin/episodes');
        $response->assertStatus(200);
        $page = (string) $response->response()->getBody();

        $this->assertStringContainsString('Harbor Lights', $page);
        $this->assertStringContainsString('S01E02', $page);
        $this->assertStringContainsString('Second', $page);
        $this->assertStringNotContainsString('S01E01', $page);
        $this->assertSame($files, $this->db->table('media_files')->countAllResults());
        $this->assertSame($titles, $this->db->table('titles')->countAllResults());
    }

    public function testTheHomePageShowsAdministratorsARowOfShowsToLookFor(): void
    {
        $this->expecting('Harbor Lights', ['1x1'], [1 => [[1, 'Pilot', '2020-01-01'], [2, 'Second', '2020-01-08'], [3, 'Third', '2020-01-15']]]);
        $this->expecting('Night Train', ['1x1', '1x2'], [1 => [[1, 'Pilot', '2020-01-01'], [2, 'Second', '2020-01-08']]]);

        $this->watchAs($this->admin);
        $page = (string) $this->visit('/')->response()->getBody();
        $row  = substr($page, (int) strpos($page, 'id="row-missing"'));

        $this->assertStringContainsString(lang('Browse.home.missing'), $page);
        $this->assertStringContainsString('Harbor Lights', $row);
        $this->assertStringContainsString(esc(lang('Browse.home.missingLine', [2, 'S01E02'])), $row);
        $this->assertStringContainsString('href="/admin/episodes"', $row);
        $this->assertStringNotContainsString('Night Train', substr($row, 0, (int) strpos($row, '</section>')));

        $this->watchAs($this->ana);
        $this->assertStringNotContainsString('row-missing', (string) $this->visit('/')->response()->getBody());
    }

    public function testTheShowPageNamesTheEpisodesThatAreNotOnTheServer(): void
    {
        $show = $this->expecting('Harbor Lights', ['1x1', '1x2', '1x4'], [1 => [
            [1, 'Pilot', '2020-01-01'],
            [2, 'Second', '2020-01-08'],
            [3, 'Third', '2020-01-15'],
            [4, 'Fourth', '2020-01-22'],
            [5, 'Fifth', '2020-01-29'],
        ]]);
        // The file of episode 2 is gone: it keeps its row, without a way to play it.
        $this->db->table('media_files')->where('id', $show['files']['1x2'])->update(['status' => 'missing', 'missing_since' => '2020-02-01 00:00:00+00']);

        $this->watchAs($this->ana);
        $page = (string) $this->visit("/titles/{$show['id']}")->response()->getBody();
        $tag  = esc(lang('Browse.title.notOnServer'));

        // Episodes 2, 3 and 5 are not on the server; 3 and 5 have no row of their own otherwise.
        $this->assertSame(3, substr_count($page, $tag));
        $this->assertStringContainsString('id="missing-3"', $page);
        $this->assertStringContainsString('id="missing-5"', $page);
        $this->assertStringContainsString(esc(lang('Browse.title.airedOn', ['2020-01-15'])), $page);
        // Newest first, the missing ones in their place.
        $order = array_map(static fn (string $id): int => (int) strpos($page, $id), ['id="missing-5"', 'id="episode-' . $show['episodes']['1x4'] . '"', 'id="missing-3"', 'id="episode-' . $show['episodes']['1x2'] . '"']);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
    }
}
