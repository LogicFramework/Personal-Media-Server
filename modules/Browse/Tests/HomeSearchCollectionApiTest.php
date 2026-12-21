<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Services\Card;
use Modules\Browse\Services\HomeContent;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Catalog\Services\Catalog;

/**
 * The home screen, the search and the collections as an app reads them: what
 * the web pages show, within the libraries the account sees.
 *
 * @internal
 */
final class HomeSearchCollectionApiTest extends ApiTestCase
{
    private const NOTHING_FOUND = ['collections' => [], 'movies' => [], 'shows' => [], 'episodes' => [], 'people' => []];

    public function testHomeMatchesTheWebHome(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $show  = $this->show('Going', ['1x1', '1x2']);
        // The year of a card comes from the release date when the file name names none.
        $this->describe($amber['id'], ['year' => null, 'release_date' => '1999-05-01', 'overview' => 'A quiet evening.']);
        $this->picture($amber['id'], 'backdrop');
        $this->watchAs($this->ana);
        $this->watch($show['files']['1x1'], 200_000);
        $this->watch($amber['file'], 200_000);
        $page  = $this->page('/');
        $token = $this->device($this->ana);

        $home = $this->read200($token, 'home');

        // The rows of what is not watched sit between the two; each segment ends where the next row begins.
        $afterContinue = explode('id="row-continue"', $page, 2)[1];
        $continue      = preg_split('/id="row-(?:unwatched-episodes|unwatched-movies|recent)"/', $afterContinue, 2)[0];
        $recent        = explode('id="row-recent"', $afterContinue, 2)[1];
        $this->assertSame($this->names($continue), array_column($home['continue'], 'name'));
        $this->assertSame($this->names($recent), array_column($home['recent'], 'name'));
        $this->assertSame([$amber['id'], $show['episodes']['1x1']], array_column($home['continue'], 'id'));
        $this->assertContains($birch['id'], array_column($home['recent'], 'id'));
        $this->assertSame(1999, $home['continue'][0]['year']);

        $episode = $home['continue'][1];
        $this->assertSame(
            ['episode', $show['id'], 1, 1, 200_000, $show['files']['1x1']],
            [$episode['kind'], $episode['show_id'], $episode['season_number'], $episode['episode_number'], $episode['position_ms'], $episode['media_file_id']],
        );

        $featured = $home['featured'];
        $this->assertSame($home['continue'][0], array_merge($featured['title'], ['poster' => $home['continue'][0]['poster']]));
        $this->assertSame($amber['file'], $featured['media_file_id']);
        $this->assertSame('A quiet evening.', $featured['overview']);
        $this->assertStringStartsWith('/artwork/pmsa_', $featured['backdrop']);
    }

    public function testALibraryHiddenWhileHomeIsBuiltKeepsTheCardAndItsYear(): void
    {
        $amber = $this->movie('Amber');
        $this->describe($amber['id'], ['year' => 1998]);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        // The library is gone by the second query.
        $gone = $this->createStub(Catalog::class);
        $gone->method('contexts')->willReturn([]);
        $home = new HomeContent(service('catalogBrowser'), $gone, service('titleArtwork'), service('viewing'), service('continueList'), service('nextUp'), service('titleCards'), service('titleFacts'), service('stateOverview'));

        $cards = $home->continueRow($this->actorOf($this->ana), $this->profiles[(int) $this->ana->id]->id);

        $this->assertSame([[$amber['id'], 1998]], array_map(static fn (Card $card): array => [$card->id, $card->year], $cards));
    }

    public function testAnEmptyHome(): void
    {
        $token = $this->device($this->ana);

        $this->assertSame(['featured' => null, 'continue' => [], 'recent' => []], $this->read200($token, 'home'));
    }

    public function testSearchGroupsAndShortText(): void
    {
        $movie = $this->movie('Harbor Lights');
        $show  = $this->show('Harbor Town', ['1x1']);
        $this->describe($show['episodes']['1x1'], ['name' => 'The Harbor Master']);
        $granite = $this->movie('Granite');
        $this->actor($granite['id'], 'Hal Harbor');
        $collection = $this->collection('Harbor Collection', [$movie['id']]);
        $token      = $this->device($this->ana);

        $found = $this->read200($token, 'search?q=harbor');

        $this->assertSame(['collections', 'movies', 'shows', 'episodes', 'people'], array_keys($found));
        $this->assertSame(
            [['id' => $collection, 'name' => 'Harbor Collection', 'poster' => null, 'state' => 'unwatched', 'movies' => 1, 'watched' => 0]],
            $found['collections'],
        );
        $this->assertSame([$movie['id']], array_column($found['movies'], 'id'));
        $this->assertSame([$show['id']], array_column($found['shows'], 'id'));
        $this->assertSame([[
            'id'             => $show['episodes']['1x1'],
            'kind'           => 'episode',
            'name'           => 'The Harbor Master',
            'year'           => null,
            'season_number'  => 1,
            'episode_number' => 1,
            'show'           => ['id' => $show['id'], 'name' => 'Harbor Town', 'year' => null],
        ]], $found['episodes']);
        $this->assertSame([[
            'name'   => 'Hal Harbor',
            'titles' => [[
                'id'             => $granite['id'],
                'kind'           => 'movie',
                'name'           => 'Granite',
                'year'           => 2001,
                'season_number'  => null,
                'episode_number' => null,
                'show'           => null,
            ]],
        ]], $found['people']);

        foreach (['search', 'search?q=a', 'search?q=+a+', 'search?q[]=x', 'search?q[]=harbor', 'search?q=zzzzzz'] as $path) {
            $this->assertSame(self::NOTHING_FOUND, $this->read200($token, $path), $path);
        }
    }

    public function testCollectionsAndOne(): void
    {
        // Release order differs from the order of the names.
        $late   = $this->movie('Alpha');
        $first  = $this->movie('Zulu');
        $middle = $this->movie('Mike');

        foreach ([[$late, 2020], [$first, 1999], [$middle, 2005]] as [$movie, $year]) {
            $this->describe($movie['id'], ['release_date' => $year . '-05-01', 'year' => $year]);
        }

        $id    = $this->collection('Letters', [$late['id'], $first['id'], $middle['id']], 'Three films.');
        $other = $this->collection('Numbers', [$this->movie('One')['id']]);
        $this->collectionPicture($id, 'poster');
        $this->collectionPicture($id, 'backdrop');
        $this->watchAs($this->ana);
        $this->watch($first['file'], 590_000);
        $token = $this->device($this->ana);

        $list = $this->read200($token, 'collections');
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 2], $list['meta']);
        $this->assertSame([$id, $other], array_column($list['data'], 'id'));
        $this->assertStringStartsWith('/artwork/pmsa_', $list['data'][0]['poster']);
        $this->assertSame(['partial', 3, 1], [$list['data'][0]['state'], $list['data'][0]['movies'], $list['data'][0]['watched']]);

        $this->assertSame(['Numbers'], array_column($this->read200($token, 'collections?q=numbres')['data'], 'name'));
        $this->assertSame(['Numbers'], array_column($this->read200($token, 'collections?per_page=1&page=2')['data'], 'name'));
        $this->assertSame(
            ['data' => [], 'meta' => ['page' => 3, 'per_page' => 1, 'total' => 2]],
            $this->read200($token, 'collections?per_page=1&page=3'),
        );
        $this->assertCount(2, $this->read200($token, 'collections?q[]=x&page=abc')['data']);

        $one = $this->read200($token, "collections/{$id}");
        $this->assertSame(
            [$id, 'Letters', 'Three films.', 'partial', 3, 1],
            [$one['id'], $one['name'], $one['overview'], $one['state'], $one['movies'], $one['watched']],
        );
        $this->assertStringStartsWith('/artwork/pmsa_', $one['poster']);
        $this->assertStringStartsWith('/artwork/pmsa_', $one['backdrop']);
        $this->assertSame(['Zulu', 'Mike', 'Alpha'], array_column($one['items'], 'name'));
        $this->assertSame($middle['id'], $one['next']['id']);
        $this->assertSame($one['items'][1], $one['next']);
        $this->assertSame([$middle['file'], '1080p'], [$one['next']['media_file_id'], $one['next']['resolution']]);

        $this->watchAs($this->ana);
        $this->watch($middle['file'], 590_000);
        $this->watch($late['file'], 590_000);

        $one = $this->read200($token, "collections/{$id}");
        $this->assertSame(['watched', 3, null], [$one['state'], $one['watched'], $one['next']]);
    }

    public function testHiddenLibrariesNeverShow(): void
    {
        $own    = $this->movie('Harbor Lights');
        $theirs = $this->movie('Harbor Secret', $this->bobs);
        $this->actor($theirs['id'], 'Bo Harbor');
        $both   = $this->collection('Harbor Both', [$own['id'], $theirs['id']]);
        $hidden = $this->collection('Harbor Vault', [$this->movie('Harbor Safe', $this->bobs)['id']]);
        $token  = $this->device($this->ana);

        $home = $this->read200($token, 'home');
        $this->assertSame([$own['id']], array_column($home['recent'], 'id'));
        $this->assertSame($own['id'], $home['featured']['title']['id']);

        $found = $this->read200($token, 'search?q=harbor');
        $this->assertSame([$own['id']], array_column($found['movies'], 'id'));
        $this->assertSame([], $found['people']);
        $this->assertSame([$both], array_column($found['collections'], 'id'));
        $this->assertSame(1, $found['collections'][0]['movies']);

        $list = $this->read200($token, 'collections');
        $this->assertSame([$both], array_column($list['data'], 'id'));
        $this->assertSame([1, 1], [$list['meta']['total'], $list['data'][0]['movies']]);

        $one = $this->read200($token, "collections/{$both}");
        $this->assertSame([1, [$own['id']]], [$one['movies'], array_column($one['items'], 'id')]);

        foreach ([$hidden, 999999, str_repeat('9', 30)] as $id) {
            $this->assertProblem($this->bearer($token, 'GET', "api/v1/collections/{$id}"), 404, 'not_found');
        }
    }

    public function testProgressInALostLibraryLeavesTheHome(): void
    {
        $own    = $this->movie('Amber');
        $theirs = $this->movie('Birch', $this->bobs);
        $this->restrictTo($this->ana, [['scope' => 'library', 'scope_id' => $this->films->id]]);
        $this->grantLibrary($this->ana, $this->bobs);
        $this->watchAs($this->ana);
        $this->watch($theirs['file'], 200_000);
        $token = $this->device($this->ana);

        $home = $this->read200($token, 'home');
        $this->assertSame([$theirs['id']], array_column($home['continue'], 'id'));
        $this->assertSame($theirs['id'], $home['featured']['title']['id']);

        $this->revokeLibrary($this->ana, $this->bobs);

        $home = $this->read200($token, 'home');
        $this->assertSame([], $home['continue']);
        $this->assertSame($own['id'], $home['featured']['title']['id']);
    }

    public function testRefusals(): void
    {
        $id         = $this->collection('Stones', [$this->movie('Amber')['id']]);

        foreach (['home', 'search?q=amber', 'collections', "collections/{$id}"] as $path) {
            $this->assertProblem($this->anonymous('GET', "api/v1/{$path}"), 401, 'unauthenticated');
        }

        $this->watchAs($this->ana);
        $this->assertSame([$id], array_column($this->read('collections')['data'], 'id'));
    }

    public function testResponsesMatchTheDescription(): void
    {
        $amber = $this->movie('Amber');
        $this->actor($amber['id'], 'Amber Pop');
        $id    = $this->collection('Amber Stones', [$amber['id']]);
        $token = $this->device($this->ana);

        $home = $this->read200($token, 'home');
        $this->assertDocumented($home, 'Home');
        $this->assertDocumented($home['featured'], 'Featured');
        $this->assertDocumented($home['recent'][0], 'Card');

        $found = $this->read200($token, 'search?q=amber');
        $this->assertDocumented($found, 'SearchResults');
        $this->assertDocumented($found['collections'][0], 'Collection');
        $this->assertDocumented($found['people'][0], 'Person');
        $this->assertDocumented($found['people'][0]['titles'][0], 'TitleRef');

        $this->assertDocumented($this->read200($token, 'collections')['data'][0], 'Collection');
        $this->assertDocumented($this->read200($token, "collections/{$id}"), 'CollectionDetails');
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        $response = $this->bearer($token, 'GET', 'api/v1/' . $path);
        $response->assertStatus(200);

        return $this->json($response);
    }
}
