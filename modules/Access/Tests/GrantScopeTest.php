<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\I18n\Time;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Library\Services\Actor;

/**
 * One policy for every scope: a member sees nothing without a grant, and the catalog answers the
 * same for libraries, single movies, series and collections, including what is added later.
 *
 * @internal
 */
final class GrantScopeTest extends AccessTestCase
{
    private int $libraryA = 0;

    private int $libraryB = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->libraryA = $this->library('Films A');
        $this->libraryB = $this->library('Films B');
    }

    public function testAMemberWithoutGrantsSeesNothing(): void
    {
        $user  = $this->memberWith([['scope' => 'all']]);
        service('accessGrants')->revokeAll((int) $user->id, (int) $user->id);
        $movie = $this->movie($this->libraryA, 'Alpha');

        $this->assertNull(service('catalog')->find($this->actor($user), $movie));
        $this->assertSame([], service('libraryAccess')->visible($this->actor($user)));
    }

    public function testAllCoversLibrariesAddedLater(): void
    {
        $user = $this->memberWith([['scope' => 'all']]);
        $late = $this->library('Added later');
        $id   = $this->movie($late, 'Late');

        $this->assertNotNull(service('catalog')->find($this->actor($user), $id));
    }

    public function testALibraryGrantCoversOnlyThatLibrary(): void
    {
        $user = $this->memberWith([['scope' => 'library', 'scope_id' => $this->libraryA]]);
        $a    = $this->movie($this->libraryA, 'Alpha');
        $b    = $this->movie($this->libraryB, 'Bravo');

        $this->assertNotNull(service('catalog')->find($this->actor($user), $a));
        $this->assertNull(service('catalog')->find($this->actor($user), $b));
    }

    public function testAMovieGrantGivesThatMovieAndNoOther(): void
    {
        $one = $this->movie($this->libraryA, 'Alpha');
        $two = $this->movie($this->libraryA, 'Bravo');
        $user = $this->memberWith([['scope' => 'movie', 'scope_id' => $one]]);

        $this->assertNotNull(service('catalog')->find($this->actor($user), $one));
        $this->assertNull(service('catalog')->find($this->actor($user), $two));
        $this->assertSame([$one], array_keys(service('catalog')->contexts($this->actor($user), [$one, $two])));
    }

    public function testASeriesGrantGivesItsSeasonsAndEpisodes(): void
    {
        $show    = $this->title('show', $this->libraryA, 'Series');
        $season  = $this->child($show, 'season', 1, null);
        $episode = $this->child($season, 'episode', 1, 1);
        $other   = $this->title('show', $this->libraryA, 'Other series');
        $user    = $this->memberWith([['scope' => 'series', 'scope_id' => $show]]);

        $this->assertNotNull(service('catalog')->find($this->actor($user), $episode));
        $this->assertNull(service('catalog')->find($this->actor($user), $other));
    }

    public function testACollectionGrantFollowsTheCollection(): void
    {
        $collection = $this->collection('Saga');
        $first      = $this->movie($this->libraryA, 'Saga 1', $collection);
        $outside    = $this->movie($this->libraryA, 'Unrelated');
        $user       = $this->memberWith([['scope' => 'collection', 'scope_id' => $collection]]);

        $this->assertNotNull(service('catalog')->find($this->actor($user), $first));
        $this->assertNull(service('catalog')->find($this->actor($user), $outside));

        // A movie added to the collection later is covered without a new grant.
        $later = $this->movie($this->libraryA, 'Saga 2', $collection);
        $this->assertNotNull(service('catalog')->find($this->actor($user), $later));
    }

    public function testGrantsMergeAndOverlapDoesNotDuplicate(): void
    {
        $movie = $this->movie($this->libraryA, 'Alpha');
        $user  = $this->memberWith([['scope' => 'library', 'scope_id' => $this->libraryA], ['scope' => 'movie', 'scope_id' => $movie]]);
        $ids   = service('catalog')->visibleIds($this->actor($user));

        $rows = db_connect()->query('SELECT id FROM (' . $ids->sql . ') AS v', $ids->binds)->getResultArray();

        $this->assertNotSame([], $rows);
        $this->assertSame(count($rows), count(array_unique(array_column($rows, 'id'))));
        $this->assertNotNull(service('catalog')->find($this->actor($user), $movie));
    }

    public function testRevokingAGrantRemovesAccessAtOnce(): void
    {
        $movie = $this->movie($this->libraryA, 'Alpha');
        $user  = $this->memberWith([['scope' => 'movie', 'scope_id' => $movie]]);

        $this->assertNotNull(service('catalog')->find($this->actor($user), $movie));

        service('accessGrants')->revokeAll((int) $user->id, (int) $user->id);

        $this->assertNull(service('catalog')->find($this->actor($user), $movie));
    }

    public function testAnExpiredGrantAndASuspendedMemberSeeNothing(): void
    {
        $movie = $this->movie($this->libraryA, 'Alpha');
        $user  = $this->memberWith([['scope' => 'movie', 'scope_id' => $movie]]);
        $admin = $this->admin('other', 'other@example.test');

        service('members')->suspend((int) $admin->id, (int) $user->id);
        $this->assertNull(service('catalog')->find($this->actor($user), $movie));

        service('members')->unsuspend((int) $admin->id, (int) $user->id);
        $this->assertNotNull(service('catalog')->find($this->actor($user), $movie));

        db_connect()->table('access_grants')->where('user_id', $user->id)->update(['expires_at' => Time::now()->getTimestamp() - 1]);
        $this->assertNull(service('catalog')->find($this->actor($user), $movie));
    }

    public function testADisabledLibraryHidesGrantedTitles(): void
    {
        $movie = $this->movie($this->libraryA, 'Alpha');
        $user  = $this->memberWith([['scope' => 'movie', 'scope_id' => $movie]]);

        db_connect()->table('libraries')->where('id', $this->libraryA)->update(['enabled' => 0]);

        $this->assertSame([], service('visibleScope')->granted($this->actor($user)));
    }

    public function testAdministratorsSeeEverything(): void
    {
        $admin = $this->admin();
        $movie = $this->movie($this->libraryB, 'Bravo');

        $this->assertNotNull(service('catalog')->find(new Actor((int) $admin->id, true), $movie));
    }

    /** @param list<array{scope: string, scope_id?: int}> $scopes */
    private function memberWith(array $scopes): \CodeIgniter\Shield\Entities\User
    {
        return $this->member('m' . random_int(1, 99999) . '@example.test', $scopes);
    }

    private function actor(\CodeIgniter\Shield\Entities\User $user): Actor
    {
        return new Actor((int) $user->id, false);
    }

    private function library(string $name): int
    {
        db_connect()->table('libraries')->insert(['name' => $name, 'kind' => 'mixed']);

        return (int) db_connect()->insertID();
    }

    private function movie(int $library, string $name, ?int $collection = null): int
    {
        return $this->title('movie', $library, $name, $collection);
    }

    private function title(string $kind, int $library, string $name, ?int $collection = null): int
    {
        db_connect()->table('titles')->insert([
            'kind' => $kind, 'library_id' => $library, 'name' => $name, 'sort_name' => $name, 'search_name' => strtolower($name),
            'match_key' => strtolower($name), 'collection_id' => $collection,
        ]);

        return (int) db_connect()->insertID();
    }

    private function child(int $parent, string $kind, int $season, ?int $episode): int
    {
        db_connect()->table('titles')->insert([
            'kind' => $kind, 'parent_id' => $parent, 'name' => $kind, 'sort_name' => $kind, 'search_name' => $kind,
            'season_number' => $season, 'episode_number' => $episode,
        ]);

        return (int) db_connect()->insertID();
    }

    private function collection(string $name): int
    {
        db_connect()->table('collections')->insert([
            'tmdb_id' => random_int(1, 999999), 'name' => $name, 'sort_name' => $name, 'search_name' => strtolower($name), 'fetched_at' => '2026-01-01 00:00:00',
        ]);

        return (int) db_connect()->insertID();
    }
}
