<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use CodeIgniter\Events\Events;
use Config\Services;
use Modules\Activity\Config\Activity;
use Modules\Activity\Services\ProfileList;
use Modules\Catalog\Events\TitlesReplaced;
use Modules\Catalog\Tests\Support\CatalogTestCase;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;

/**
 * Renamed and moved files keep their watch data (LIB-07, T3.4), and nothing a
 * scan finds or fails to find deletes any (LIB-05). Real scans and GuessIt; the
 * pretend prober makes every file one minute long.
 *
 * @internal
 */
final class MovedFilesTest extends CatalogTestCase
{
    private int $profile;
    private int $other;
    private Actor $actor;

    protected function setUp(): void
    {
        Events::removeAllListeners(TitlesReplaced::EVENT);

        parent::setUp();

        config(Activity::class)->recordAfterSeconds = 5;

        foreach (['catalog', 'catalogCorrection', 'watchProgress', 'viewing', 'continueList', 'watchHistory', 'nextUp', 'profileLists', 'moveActivity', 'accounts', 'profiles', 'libraryAccess', 'folderAccess', 'folderGrants', 'librarySharing'] as $name) {
            Services::resetSingle($name);
        }

        require ROOTPATH . 'modules/Activity/Config/Events.php';

        $account       = service('accounts')->create('keeper', 'throwaway-Lantern-47', AccountService::ROLE_ADMIN);
        $this->actor   = new Actor((int) $account->id, true);
        // Two viewers: one identity per account, so the second viewer is a second account.
        $second        = service('accounts')->create('second', 'throwaway-Lantern-47', AccountService::ROLE_ADMIN);
        $this->profile = service('profiles')->identity($account)->id;
        $this->other   = service('profiles')->identity($second)->id;
    }

    protected function tearDown(): void
    {
        config(Activity::class)->recordAfterSeconds = 60;

        parent::tearDown();
    }

    public function testARenamedFileKeepsItsProgress(): void
    {
        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->file('movies/Ember (2010).mkv', 'ember');
        $library = $this->filled();
        $id      = $this->titleId('Northbound');
        $this->play('Northbound (2003).mkv', 30_000);
        $before = $this->activity();

        mkdir($this->root . '/movies/Sorted');
        rename($this->root . '/movies/Northbound (2003).mkv', $this->root . '/movies/Sorted/Southbound (2004).mkv');
        $this->catalogue($library);

        $this->assertSame($id, $this->titleId('Southbound'));
        $this->assertSame($before, $this->activity());
        $this->assertSame(30_000, $this->resumeAt($id));
    }

    public function testARenumberedEpisodeTakesItsProgressAlong(): void
    {
        $this->file('tv/Ember/Season 1/Ember S01E01.mkv', 'one');
        $this->file('tv/Ember/Season 1/Ember S01E02.mkv', 'two');
        $library = $this->shows();
        $this->catalogue($library);
        $this->play('Ember/Season 1/Ember S01E01.mkv', 30_000);
        $this->play('Ember/Season 1/Ember S01E01.mkv', 40_000, $this->other);

        rename($this->root . '/tv/Ember/Season 1/Ember S01E01.mkv', $this->root . '/tv/Ember/Season 1/Ember S01E04.mkv');
        $this->catalogue($library);

        $id = $this->episodeOf('Ember', 4);
        $this->assertSame([30_000, 40_000], [$this->resumeAt($id), $this->resumeAt($id, $this->other)]);

        foreach ($this->activity() as $rows) {
            $this->assertSame([$id, $id], array_map(intval(...), array_column($rows, 'title_id')));
        }
    }

    public function testARenamedShowFolderKeepsTheShowInProgress(): void
    {
        $this->file('tv/Embr/Season 1/Embr S01E01.mkv', 'one');
        $this->file('tv/Embr/Season 1/Embr S01E02.mkv', 'two');
        $this->file('tv/Embr/Season 1/Embr S01E03.mkv', 'three');
        $library = $this->shows();
        $this->catalogue($library);
        $this->play('Embr/Season 1/Embr S01E01.mkv', 60_000);
        $this->play('Embr/Season 1/Embr S01E02.mkv', 30_000);

        mkdir($this->root . '/tv/Ember/Season 1', recursive: true);

        foreach ([1, 2, 3] as $number) {
            rename(
                $this->root . "/tv/Embr/Season 1/Embr S01E0{$number}.mkv",
                $this->root . "/tv/Ember/Season 1/Ember S01E0{$number}.mkv",
            );
        }

        $this->catalogue($library);

        $entries = service('continueList')->continueWatching($this->actor, $this->profile, 1, 50)['data'];
        $this->assertSame([$this->episodeOf('Ember', 2)], array_map(static fn (array $e): int => $e['title']['id'], $entries));
        $this->assertSame(30_000, $entries[0]['position_ms']);
        $this->assertSame('watched', service('viewing')->state($this->actor, $this->profile, $this->episodeOf('Ember', 1))['state']);
        // What is left of the old show does not count.
        $old = service('viewing')->state($this->actor, $this->profile, $this->titleId('Embr', 'show'));
        $this->assertSame(['unwatched', 0], [$old['state'], $old['episodes']]);
    }

    public function testAMovieRenamedIntoAnotherOneMergesTheProgress(): void
    {
        $this->file('movies/Aspen (2001) 1080p.mkv', 'big');
        $this->file('movies/Birch (2001) 720p.mkv', 'small');
        $library = $this->filled();
        $target  = $this->titleId('Aspen');
        $this->play('Aspen (2001) 1080p.mkv', 20_000);
        $this->play('Birch (2001) 720p.mkv', 30_000);

        rename($this->root . '/movies/Birch (2001) 720p.mkv', $this->root . '/movies/Aspen (2001) 720p.mkv');
        $this->catalogue($library);

        // The later activity wins; both viewings stay in the history.
        $this->assertSame(30_000, $this->resumeAt($target));
        $this->assertCount(1, $this->activity()['playback_progress']);
        $this->assertCount(2, $this->activity()['watch_history']);
    }

    public function testATitleThatKeepsAFileKeepsItsProgress(): void
    {
        $this->file('movies/Ember (2010) 1080p.mkv', 'big');
        $this->file('movies/Ember (2010) 720p.mkv', 'small');
        $library = $this->filled();
        $this->play('Ember (2010) 720p.mkv', 30_000);
        $before = $this->activity();

        rename($this->root . '/movies/Ember (2010) 720p.mkv', $this->root . '/movies/Cinder (2011) 720p.mkv');
        $this->catalogue($library);

        $this->assertSame($before, $this->activity());
    }

    public function testAMissingFolderDeletesNothing(): void
    {
        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->file('movies/Ember (2010).mkv', 'ember');
        $library = $this->filled();
        $this->play('Northbound (2003).mkv', 30_000);
        $this->play('Ember (2010).mkv', 40_000);
        $before = $this->activity();

        // Gone, then empty as an unmounted disk looks.
        rename($this->root . '/movies', $this->root . '/elsewhere');
        $this->catalogue($library);
        mkdir($this->root . '/movies');
        $this->catalogue($library);
        $this->assertSame($before, $this->activity());

        rmdir($this->root . '/movies');
        rename($this->root . '/elsewhere', $this->root . '/movies');
        unlink($this->root . '/movies/Northbound (2003).mkv');
        $this->catalogue($library);
        $this->assertSame($before, $this->activity());

        $this->libraries->purgeMissing($library->id);
        $this->runJobs();
        $this->assertSame(30_000, $this->resumeAt($this->titleId('Northbound')));

        $this->file('movies/Northbound (2003).mkv', 'another copy');
        $this->catalogue($library);
        $this->assertCount(2, service('continueList')->continueWatching($this->actor, $this->profile, 1, 50)['data']);
    }

    public function testProgressFollowsWhenAPersonMergesTwoMovies(): void
    {
        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->file('movies/North Bound (2003).mkv', 'again');
        $this->filled();
        $from = $this->titleId('North Bound');
        $into = $this->titleId('Northbound');
        $this->play('North Bound (2003).mkv', 30_000);

        service('catalogCorrection')->merge($from, $into);

        $this->assertSame(30_000, $this->resumeAt($into));
    }

    public function testProgressFollowsWhenAPersonSaysWhatAFileIs(): void
    {
        $this->file('movies/Unclear (2003).mkv', 'north');
        $this->filled();
        $this->play('Unclear (2003).mkv', 30_000);

        $movie = service('catalogCorrection')->assignMovie((int) $this->rows()['Unclear (2003).mkv']['id'], 'Northbound', 2003, 1);

        $this->assertSame(30_000, $this->resumeAt($movie));
    }

    public function testListsFollowAMovieRenamedIntoAnotherOne(): void
    {
        $this->file('movies/Aspen (2001) 1080p.mkv', 'big');
        $this->file('movies/Birch (2001) 720p.mkv', 'small');
        $library = $this->filled();
        $target  = $this->titleId('Aspen');
        $this->keep(ProfileList::Favorites, $this->titleId('Birch'));
        $this->keep(ProfileList::Watchlist, $this->titleId('Birch'), $this->other);
        $this->keep(ProfileList::Watchlist, $target, $this->other);

        rename($this->root . '/movies/Birch (2001) 720p.mkv', $this->root . '/movies/Aspen (2001) 720p.mkv');
        $this->catalogue($library);

        $this->assertSame([[$target], []], [$this->kept(ProfileList::Favorites), $this->kept(ProfileList::Watchlist)]);
        $this->assertSame([[], [$target]], [$this->kept(ProfileList::Favorites, $this->other), $this->kept(ProfileList::Watchlist, $this->other)]);
    }

    public function testListsFollowARenamedShowFolderOnlyOnceNothingIsLeft(): void
    {
        $this->file('tv/Embr/Season 1/Embr S01E01.mkv', 'one');
        $this->file('tv/Embr/Season 1/Embr S01E02.mkv', 'two');
        $library = $this->shows();
        $this->catalogue($library);
        $old = $this->titleId('Embr', 'show');
        $this->keep(ProfileList::Favorites, $old);
        $this->keep(ProfileList::Watchlist, $old, $this->other);
        mkdir($this->root . '/tv/Ember/Season 1', recursive: true);

        rename($this->root . '/tv/Embr/Season 1/Embr S01E01.mkv', $this->root . '/tv/Ember/Season 1/Ember S01E01.mkv');
        $this->catalogue($library);

        // One episode is still there: the show keeps its place.
        $this->assertSame([$old], $this->kept(ProfileList::Favorites));

        rename($this->root . '/tv/Embr/Season 1/Embr S01E02.mkv', $this->root . '/tv/Ember/Season 1/Ember S01E02.mkv');
        $this->catalogue($library);

        $new = $this->titleId('Ember', 'show');
        $this->assertSame([$new], $this->kept(ProfileList::Favorites));
        $this->assertSame([$new], $this->kept(ProfileList::Watchlist, $this->other));
        $this->assertSame([], $this->kept(ProfileList::Watchlist));
    }

    public function testListsFollowWhenAPersonMergesTwoMovies(): void
    {
        $this->file('movies/Northbound (2003).mkv', 'north');
        $this->file('movies/North Bound (2003).mkv', 'again');
        $this->filled();
        $from = $this->titleId('North Bound');
        $into = $this->titleId('Northbound');
        $this->keep(ProfileList::Favorites, $from);

        service('catalogCorrection')->merge($from, $into);

        $this->assertSame([$into], $this->kept(ProfileList::Favorites));
    }

    private function keep(ProfileList $list, int $titleId, ?int $profile = null): void
    {
        service('profileLists')->set($this->actor, $profile ?? $this->profile, $list, $titleId, true);
    }

    /** @return list<int> */
    private function kept(ProfileList $list, ?int $profile = null): array
    {
        return array_keys(service('profileLists')->addedAt($profile ?? $this->profile, $list));
    }

    private function filled(): Library
    {
        $library = $this->library();
        $this->catalogue($library);

        return $library;
    }

    private function play(string $path, int $position, ?int $profile = null): void
    {
        $id = (int) $this->rows()[$path]['id'];
        service('watchProgress')->report($profile ?? $this->profile, $id, $position, false, 'browser');
    }

    private function resumeAt(int $titleId, ?int $profile = null): int
    {
        return service('viewing')->state($this->actor, $profile ?? $this->profile, $titleId)['position_ms'];
    }

    private function episodeOf(string $show, int $number): int
    {
        $row = $this->db->query(
            'SELECT e.id FROM titles AS e JOIN titles AS s ON s.id = e.parent_id JOIN titles AS p ON p.id = s.parent_id
             WHERE p.name = ? AND e.episode_number = ?',
            [$show, $number],
        )->getRowArray();
        $this->assertNotNull($row);

        return (int) $row['id'];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function activity(): array
    {
        return [
            'playback_progress' => $this->db->table('playback_progress')->orderBy('profile_id')->orderBy('title_id')->get()->getResultArray(),
            'watch_history'     => $this->db->table('watch_history')->orderBy('profile_id')->orderBy('id')->get()->getResultArray(),
        ];
    }
}
