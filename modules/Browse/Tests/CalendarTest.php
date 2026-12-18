<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use CodeIgniter\I18n\Time;
use DateTimeImmutable;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Catalog\Services\ExpectedEpisode;
use Modules\Catalog\Services\ExpectedShow;

/**
 * The calendar lists the episodes that air in the coming days.
 *
 * @internal
 */
final class CalendarTest extends ActivityTestCase
{
    /**
     * @param list<array{int, string, string}> $episodes number, name and air date of season 1
     *
     * @return array{id: int, seasons: array<int, int>, episodes: array<string, int>, files: array<string, int>}
     */
    private function airing(string $name, array $episodes): array
    {
        $show = $this->show($name, ['1x1']);
        $this->db->table('titles')->where('id', $show['id'])->update(['metadata_status' => 'matched', 'tmdb_id' => 1000 + $show['id']]);
        $fetched = [1 => array_map(static fn (array $e): ExpectedEpisode => new ExpectedEpisode(1, $e[0], $e[1], $e[2]), $episodes)];
        $this->assertTrue(service('expectedEpisodes')->store(new ExpectedShow($show['id'], 1000 + $show['id'], []), $fetched, [1], new DateTimeImmutable()));

        return $show;
    }

    private function day(int $offset): string
    {
        return Time::now(app_timezone())->addDays($offset)->format('Y-m-d');
    }

    public function testTheComingEpisodesOfTheProfilesShowsAreListedByDay(): void
    {
        $harbor = $this->airing('Harbor Lights', [[1, 'Pilot', $this->day(-30)], [2, 'Second Tide', $this->day(1)], [3, 'Far Away', $this->day(40)]]);
        $this->airing('Night Train', [[1, 'Pilot', $this->day(-30)], [2, 'Last Stop', $this->day(3)]]);
        $this->watchAs($this->ana);
        $this->watch($harbor['files']['1x1'], 60_000);

        $mine = (string) $this->visit('/calendar')->response()->getBody();
        $this->assertStringContainsString('Second Tide', $mine);
        $this->assertStringContainsString(esc(lang('Browse.calendar.tomorrow')), $mine);
        $this->assertStringNotContainsString('Far Away', $mine);
        $this->assertStringNotContainsString('Pilot', $mine);
        // Not started by this profile.
        $this->assertStringNotContainsString('Last Stop', $mine);

        $all = (string) $this->visit('/calendar?all=1')->response()->getBody();
        $this->assertStringContainsString('Last Stop', $all);
        $this->assertLessThan(strpos($all, 'Last Stop'), strpos($all, 'Second Tide'));
    }

    public function testShowsOfLibrariesTheAccountCannotSeeAreLeftOut(): void
    {
        $this->airing('Harbor Lights', [[1, 'Pilot', $this->day(-30)], [2, 'Second Tide', $this->day(1)]]);
        $this->db->table('libraries')->update(['enabled' => 0]);
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('Second Tide', (string) $this->visit('/calendar?all=1')->response()->getBody());
    }
}
