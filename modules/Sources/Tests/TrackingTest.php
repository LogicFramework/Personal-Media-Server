<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Tracking\EpisodeLine;
use Modules\Sources\Tracking\EpisodeStatus;
use Modules\Sources\Tracking\FollowView;
use Modules\Sources\Tracking\SeriesTracking;
use Modules\Sources\Tracking\TrackingRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Following shows and the status of their episodes per profile (EXT-11, EXT-12, T9.9).
 *
 * @internal
 */
final class TrackingTest extends ActivityTestCase
{
    private SeriesTracking $tracking;
    private int $anaProfile;
    private int $bobProfile;
    private int $source;

    protected function setUp(): void
    {
        parent::setUp();

        $now                = new DateTimeImmutable('2026-12-10 12:00:00', new DateTimeZone('UTC'));
        $this->tracking     = new SeriesTracking(new TrackingRepository($this->db), static fn (): DateTimeImmutable => $now);
        $this->anaProfile   = $this->profiles[(int) $this->ana->id]->id;
        $this->bobProfile   = $this->profiles[(int) $this->bob->id]->id;

        $this->db->table('external_sources')->insert(['name' => 'Example', 'base_url' => 'https://example.org/']);
        $this->source = (int) $this->db->insertID();
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    private function watched(int $profile, int $titleId, string $when): void
    {
        $this->db->table('playback_progress')->insert([
            'profile_id' => $profile, 'title_id' => $titleId, 'state' => 'watched', 'position_ms' => 0, 'duration_ms' => 600_000, 'play_count' => 1, 'last_played_at' => $when,
        ]);
    }

    /** @param list<ExternalItem> $items */
    private function published(array $items): void
    {
        (new ItemRepository($this->db))->record($this->source, $items);
    }

    private function item(string $show, int $season, int $episode, string $published): ExternalItem
    {
        return new ExternalItem(ExternalItem::EPISODE, $show, "https://example.org/{$show}/{$season}/{$episode}", $season, $episode, $this->at($published));
    }

    /** @return array<string, string> code => status */
    private function statuses(FollowView $view): array
    {
        $out = [];

        foreach ($view->episodes as $line) {
            $out[$line->code()] = $line->status;
        }

        return $out;
    }

    private function viewOf(int $profile, int $series): FollowView
    {
        $view = $this->tracking->view($profile, $series);
        $this->assertNotNull($view);

        return $view;
    }

    /** @return iterable<string, array{bool, ?string, ?string, string}> */
    public static function statusCases(): iterable
    {
        yield 'file in library'            => [true, '2026-01-01', null, 'available'];
        yield 'future air date'            => [false, '2026-12-20', null, 'upcoming'];
        yield 'future publication'         => [false, null, '2026-12-11 08:00:00', 'upcoming'];
        yield 'published a few days ago'   => [false, null, '2026-12-07 08:00:00', 'newly_published'];
        yield 'published long ago'         => [false, null, '2026-10-01 08:00:00', 'missing'];
        yield 'aired long ago, no file'    => [false, '2026-09-01', null, 'missing'];
        yield 'aired days ago, no report'  => [false, '2026-12-08', null, 'missing'];
        yield 'no date at all'             => [false, null, null, 'upcoming'];
    }

    #[DataProvider('statusCases')]
    public function testStatusFollowsTheFiveFacts(bool $inLibrary, ?string $air, ?string $published, string $expected): void
    {
        $status = EpisodeStatus::of($inLibrary, $air === null ? null : $this->at($air), $published === null ? null : $this->at($published), $this->at('2026-12-10 12:00:00'));

        $this->assertSame($expected, $status);
    }

    public function testAFollowedLibraryShowListsItsEpisodesWithTheNextToWatch(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2', '1x3']);
        $this->tracking->follow($this->anaProfile, $show['id']);

        $series = $this->tracking->overview($this->anaProfile);
        $this->assertCount(1, $series);
        $this->assertSame('Ember', $series[0]->name);
        $this->assertSame(['S01E01' => 'available', 'S01E02' => 'available', 'S01E03' => 'available'], $this->statuses($series[0]));
        $this->assertSame('S01E01', $series[0]->next?->code());
    }

    public function testWatchStateIsEachProfilesOwn(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->tracking->follow($this->bobProfile, $show['id']);
        $this->watched($this->anaProfile, $show['episodes']['1x1'], '2026-12-09 20:00:00+00');

        $this->assertSame('S01E02', $this->viewOf($this->anaProfile, $id)->next?->code());
        $this->assertSame('S01E01', $this->viewOf($this->bobProfile, $id)->next?->code());
        $this->assertSame('watched', $this->viewOf($this->anaProfile, $id)->episodes[0]->watch);
        $this->assertSame('unwatched', $this->viewOf($this->bobProfile, $id)->episodes[0]->watch);

        // A profile that does not follow the show sees nothing of it.
        $this->assertNull($this->tracking->view($this->bobProfile, 999_999));
        $this->tracking->unfollow($this->bobProfile, $id);
        $this->assertNull($this->tracking->view($this->bobProfile, $id));
        $this->assertSame([], $this->tracking->overview($this->bobProfile));
        $this->assertNotNull($this->tracking->view($this->anaProfile, $id));
    }

    public function testSourceItemsAddNewlyPublishedAndMissingEpisodes(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->published([
            $this->item('Ember', 1, 3, '2026-12-08 18:00:00'),
            $this->item('Ember', 1, 5, '2026-10-01 18:00:00'),
            $this->item('Ember', 1, 2, '2026-12-01 18:00:00'),
            $this->item('Somebody Else', 1, 1, '2026-12-08 18:00:00'),
        ]);
        $this->tracking->refreshAll();

        $this->assertSame(
            ['S01E01' => 'available', 'S01E02' => 'available', 'S01E03' => 'newly_published', 'S01E05' => 'missing'],
            $this->statuses($this->viewOf($this->anaProfile, $id)),
        );

        $states = array_column($this->db->table('external_items')->get()->getResultArray(), 'match_status', 'name');
        $this->assertSame('matched', $states['Ember']);
        $this->assertSame('pending', $states['Somebody Else'], 'nobody follows it');
    }

    public function testAnEpisodeNotInTheLibraryKnowsItsPageOnTheSource(): void
    {
        $show = $this->show('Ember', ['1x1']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->published([$this->item('Ember', 1, 3, '2026-12-08 18:00:00')]);
        $this->tracking->refreshAll();

        $pages = [];
        foreach ($this->viewOf($this->anaProfile, $id)->episodes as $line) {
            $pages[$line->code()] = $line->pageUrl;
        }

        $this->assertNotNull($pages['S01E03']);
        $this->assertNull($pages['S01E01']);
    }

    public function testUpcomingEpisodesComeFromLibraryMetadata(): void
    {
        $show    = $this->show('Ember', ['1x1']);
        $season  = $show['seasons'][1];
        $future  = $this->titles()->episode($season, 1, 2, '', '');
        $this->db->table('titles')->where('id', $future)->update(['release_date' => '2026-12-17']);
        $undated = $this->titles()->episode($season, 1, 3, '', '');

        $id = $this->tracking->follow($this->anaProfile, $show['id']);

        $this->assertSame(['S01E01' => 'available', 'S01E02' => 'upcoming'], $this->statuses($this->viewOf($this->anaProfile, $id)), 'an episode without a date or file is not expected');
        $this->assertGreaterThan(0, $undated);
    }

    public function testGapsAndWhatIsNewSinceTheLastWatched(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2', '1x4']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->published([
            $this->item('Ember', 1, 3, '2026-09-01 18:00:00'),
            $this->item('Ember', 1, 5, '2026-12-09 18:00:00'),
            $this->item('Ember', 1, 6, '2026-12-20 18:00:00'),
        ]);
        $this->tracking->refreshAll();
        $this->watched($this->anaProfile, $show['episodes']['1x2'], '2026-11-01 20:00:00+00');

        $view = $this->viewOf($this->anaProfile, $id);

        $this->assertSame(['S01E01' => 'available', 'S01E02' => 'available', 'S01E03' => 'missing', 'S01E04' => 'available', 'S01E05' => 'newly_published', 'S01E06' => 'upcoming'], $this->statuses($view));
        $this->assertSame(['S01E03'], array_map(static fn (EpisodeLine $l): string => $l->code(), $view->gaps), 'only a hole before an episode in the library');
        $this->assertSame(['S01E05'], array_map(static fn (EpisodeLine $l): string => $l->code(), $view->newSinceLastWatched));
        $this->assertSame('S01E01', $view->next?->code());
    }

    public function testSpecialsAreLeftOutUnlessTheProfileIncludesThem(): void
    {
        $show = $this->show('Ember', ['0x1', '1x1']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->tracking->follow($this->bobProfile, $show['id'], includeSpecials: true);

        $this->assertSame(['S01E01'], array_keys($this->statuses($this->viewOf($this->anaProfile, $id))));
        $this->assertSame(['S00E01', 'S01E01'], array_keys($this->statuses($this->viewOf($this->bobProfile, $id))));
    }

    public function testADegradedOrEmptyScanRemovesNothing(): void
    {
        $show = $this->show('Ember', ['1x1']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->published([$this->item('Ember', 1, 2, '2026-12-08 18:00:00'), $this->item('Ember', 1, 3, '2026-12-09 18:00:00')]);
        $this->tracking->refreshAll();
        $before = $this->statuses($this->viewOf($this->anaProfile, $id));
        $this->assertCount(3, $before);

        // The source's layout changed: its scans find nothing, it is degraded, and refreshes keep running.
        $this->db->table('external_sources')->where('id', $this->source)->update(['status' => 'degraded', 'consecutive_bad_runs' => 3]);
        $this->published([]);
        $this->tracking->refreshAll();
        $this->tracking->refreshAll();

        $this->assertSame($before, $this->statuses($this->viewOf($this->anaProfile, $id)));
        $this->assertSame(2, $this->db->table('external_items')->countAllResults());
        $this->assertSame(3, $this->db->table('tracked_episodes')->countAllResults());
    }

    public function testAFileThatGoesMissingMakesTheEpisodeMissingNotGone(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->db->table('media_files')->where('id', $show['files']['1x2'])->update(['status' => 'missing', 'missing_since' => '2026-12-09 10:00:00+00']);

        // The library knows no air date, so a vanished file leaves an episode nobody dated.
        $this->assertSame(['S01E01' => 'available', 'S01E02' => 'upcoming'], $this->statuses($this->viewOf($this->anaProfile, $id)));

        $this->db->table('titles')->where('id', $show['episodes']['1x2'])->update(['release_date' => '2026-12-01']);
        $this->tracking->refresh($id);
        $this->assertSame(['S01E01' => 'available', 'S01E02' => 'missing'], $this->statuses($this->viewOf($this->anaProfile, $id)));
    }

    public function testAShowFollowedByNameGetsItsLibraryShowLater(): void
    {
        $id = $this->tracking->follow($this->anaProfile, null, 'Ember');
        $this->published([$this->item('Ember', 1, 1, '2026-12-08 18:00:00')]);
        $this->tracking->refreshAll();
        $this->assertSame(['S01E01' => 'newly_published'], $this->statuses($this->viewOf($this->anaProfile, $id)));

        $show = $this->show('Ember', ['1x1']);
        $this->tracking->refreshAll();

        $this->assertSame($show['id'], (int) $this->db->table('tracked_series')->where('id', $id)->get()->getRowArray()['title_id']);
        $this->assertSame(['S01E01' => 'available'], $this->statuses($this->viewOf($this->anaProfile, $id)));
        $this->assertSame($id, $this->tracking->follow($this->bobProfile, null, 'ember'), 'one name, one tracked show');
    }

    public function testAnAmbiguousNameGoesToReviewAndIsNotAssigned(): void
    {
        $a = $this->tracking->follow($this->anaProfile, null, 'Ember');
        $this->db->table('tracked_series')->insert(['name' => 'Ember', 'search_name' => 'ember']);
        $this->published([$this->item('Ember', 1, 1, '2026-12-08 18:00:00')]);
        $this->tracking->refreshAll();

        $row = $this->db->table('external_items')->get()->getRowArray();
        $this->assertSame('review', $row['match_status']);
        $this->assertNull($row['series_id']);
        $this->assertSame([], $this->statuses($this->viewOf($this->anaProfile, $a)));
    }

    public function testOnlyShowsAreFollowedAndNamesAreChecked(): void
    {
        $movie = $this->movie('Aspen');

        $this->expectException(\InvalidArgumentException::class);
        $this->tracking->follow($this->anaProfile, $movie['id']);
    }

    public function testAnEmptyNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tracking->follow($this->anaProfile, null, '   ');
    }

    public function testFollowsGoWithTheirProfileButTheShowAndItsEpisodesStay(): void
    {
        $show = $this->show('Ember', ['1x1']);
        $id   = $this->tracking->follow($this->anaProfile, $show['id']);
        $this->db->table('profiles')->where('id', $this->anaProfile)->delete();

        $this->assertSame(0, $this->db->table('series_follows')->where('series_id', $id)->countAllResults());
        $this->assertSame(1, $this->db->table('tracked_episodes')->where('series_id', $id)->countAllResults());
    }
}
