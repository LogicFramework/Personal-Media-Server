<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Repositories\HistoryRepository;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Library\Services\Actor;

/**
 * Viewing statistics count the history as it is: one viewing per row, from its first report to its
 * last, an episode for its show. Each person sees their own; an administrator sees everyone's.
 *
 * @internal
 */
final class ViewingStatisticsTest extends BrowseTestCase
{
    private function viewing(int $profileId, int $titleId, string $start, int $minutes, bool $completed = false, string $target = 'browser'): void
    {
        $begin = new DateTimeImmutable($start, new DateTimeZone('UTC'));
        $this->db->table('watch_history')->insert([
            'profile_id' => $profileId, 'title_id' => $titleId, 'started_at' => $begin->format('Y-m-d H:i:s.uP'),
            'ended_at'   => $begin->modify("+{$minutes} minutes")->format('Y-m-d H:i:s.uP'), 'completed' => $completed ? 1 : 0, 'target' => $target,
        ]);
    }

    public function testAPersonSeesWhatTheyWatchedCountedAsTheHistoryCountsIt(): void
    {
        $amber = $this->movie('Amber');
        $show  = $this->show('Harbour', ['1x1', '1x2']);
        $dune  = $this->movie('Dune', $this->bobs);
        $drama = $this->genre($show['id'], 'Drama');
        $this->genre($amber['id'], 'Comedy');
        $ana = $this->profiles[(int) $this->ana->id]->id;
        $bob = $this->profiles[(int) $this->bob->id]->id;

        $this->viewing($ana, $show['episodes']['1x1'], '2026-11-02 20:00:00', 60, true);
        $this->viewing($ana, $show['episodes']['1x2'], '2026-11-03 20:00:00', 30, false, 'cast');
        $this->viewing($ana, $amber['id'], '2026-12-01 21:00:00', 90, true);
        // Another year, and another person: neither counts here.
        $this->viewing($ana, $amber['id'], '2025-06-01 21:00:00', 120, true);
        $this->viewing($bob, $dune['id'], '2026-11-10 21:00:00', 100, true);

        $stats = service('viewingStatistics')->of(new Actor((int) $this->ana->id, false), $ana, 2026, new DateTimeImmutable('2026-12-19 12:00:00', new DateTimeZone('UTC')));

        $this->assertSame(['viewings' => 3, 'hours' => 3.0, 'finished' => 2, 'shows' => 1, 'movies' => 1], $stats['totals']);
        $this->assertSame([['id' => $show['id'], 'name' => 'Harbour', 'viewings' => 2, 'hours' => 1.5, 'url' => '/titles/' . $show['id']]], $stats['shows']);
        $this->assertSame(['Drama' => 2, 'Comedy' => 1], $stats['genres']);
        $this->assertSame(['browser' => 2, 'cast' => 1], $stats['targets']);
        $this->assertCount(12, $stats['months']);
        $this->assertSame('2026-01', $stats['months'][0]['month']->format('Y-m'));
        $this->assertSame([1.5, 1.5], [$stats['months'][10]['hours'], $stats['months'][11]['hours']]);
        $this->assertSame([2025, 2026], $stats['years']);
        $this->assertSame([], $stats['people']);
        $this->assertGreaterThan(0, $drama);

        // A title she can no longer open still counts, without a link.
        $this->revokeLibrary($this->ana, $this->films);
        $this->freshServices();
        $after = service('viewingStatistics')->of(new Actor((int) $this->ana->id, false), $ana, 2026, new DateTimeImmutable('2026-12-19 12:00:00', new DateTimeZone('UTC')));
        $this->assertSame(3, $after['totals']['viewings']);
        $this->assertNull($after['movies'][0]['url']);
    }

    public function testViewingsOfDeletedTitlesStillCountUnderTheirNames(): void
    {
        $amber   = $this->movie('Amber');
        $show    = $this->show('Harbour', ['2x3']);
        $ana     = $this->profiles[(int) $this->ana->id]->id;
        $history = new HistoryRepository($this->db);
        $at      = new DateTimeImmutable('2026-11-02 20:00:00', new DateTimeZone('UTC'));
        $history->insert($ana, $show['episodes']['2x3'], 'browser', $at, false);
        $history->extend($history->latest($ana, $show['episodes']['2x3'], 'browser')['id'] ?? 0, $at->modify('+40 minutes'), true);
        $history->insert($ana, $amber['id'], 'cast', $at->modify('+1 day'), false);
        $history->extend($history->latest($ana, $amber['id'], 'cast')['id'] ?? 0, $at->modify('+1 day +80 minutes'), false);
        // Renamed after it was watched: the name at deletion is the one kept.
        $this->db->table('titles')->where('id', $show['id'])->update(['name' => 'The Harbour']);

        $this->db->table('titles')->whereIn('id', [$show['id'], $amber['id']])->delete();
        $this->assertSame(0, $this->db->table('titles')->where('id', $show['episodes']['2x3'])->countAllResults());
        $this->assertSame(2, $this->db->table('watch_history')->where('title_id', null)->countAllResults());

        $this->freshServices();
        $stats = service('viewingStatistics')->of(new Actor((int) $this->ana->id, false), $ana, 2026, new DateTimeImmutable('2026-12-19 12:00:00', new DateTimeZone('UTC')));
        $this->assertSame(['viewings' => 2, 'hours' => 2.0, 'finished' => 1, 'shows' => 1, 'movies' => 1], $stats['totals']);
        $this->assertSame([['id' => $show['id'], 'name' => 'The Harbour', 'viewings' => 1, 'hours' => 0.7, 'url' => null]], $stats['shows']);
        $this->assertSame([['id' => $amber['id'], 'name' => 'Amber', 'viewings' => 1, 'hours' => 1.3, 'url' => null]], $stats['movies']);
        $this->assertSame(['browser' => 1, 'cast' => 1], $stats['targets']);

        $report = service('viewingReport')->history(null, 1);
        $this->assertSame(2, $report['total']);
        $this->assertSame(['Amber', 'movie', null, null], [$report['rows'][0]['title'], $report['rows'][0]['kind'], $report['rows'][0]['season'], $report['rows'][0]['episode']]);
        $this->assertSame(['The Harbour', 'episode', 2, 3], [$report['rows'][1]['title'], $report['rows'][1]['kind'], $report['rows'][1]['season'], $report['rows'][1]['episode']]);

        // Deleting the profile still takes its history with it.
        $this->db->table('profiles')->where('id', $ana)->delete();
        $this->assertSame(0, $this->db->table('watch_history')->countAllResults());
    }

    public function testThePagesShowOnlyOnesOwnAndEveryoneToAnAdministrator(): void
    {
        $amber = $this->movie('Amber');
        $dune  = $this->movie('Dune', $this->bobs);
        $year  = (int) gmdate('Y');
        $this->viewing($this->profiles[(int) $this->ana->id]->id, $amber['id'], gmdate('Y-m-d') . ' 00:00:01', 45, true);
        $this->viewing($this->profiles[(int) $this->bob->id]->id, $dune['id'], gmdate('Y-m-d') . ' 00:00:01', 30, true);

        $this->watchAs($this->ana);
        $page = $this->page('statistics');
        $this->assertStringContainsString(esc(lang('Browse.stats.yearTitle', [$year])), $page);
        $this->assertStringContainsString('Amber', $page);
        $this->assertStringNotContainsString('Dune', $page);
        // A table the screen reader can read, with a drawn bar beside each number.
        $this->assertStringContainsString('<caption>' . esc(lang('Browse.stats.topMovies')) . '</caption>', $page);
        $this->assertStringContainsString('<rect width="100"', $page);
        $this->assertStringContainsString('href="/statistics"', $page);
        $this->assertStringContainsString(esc(lang('Browse.stats.nothing')), $this->page('statistics?year=2001'));
        $this->assertStringContainsString(esc(lang('Browse.stats.yearTitle', [$year])), $this->page('statistics?year=9999'));

        $this->watchAs($this->admin);
        $admin = $this->page('admin/statistics');
        $this->assertStringContainsString('Amber', $admin);
        $this->assertStringContainsString('Dune', $admin);
        $this->assertStringContainsString(esc(lang('Browse.stats.people')), $admin);

        $this->watchAs($this->ana);
        $this->assertSame(403, $this->visit('admin/statistics')->response()->getStatusCode());
    }
}
