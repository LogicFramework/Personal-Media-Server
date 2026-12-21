<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Config\Services;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Library\Services\Actor;

/**
 * A member's highest age rating (PRO-05): a title rated above it is invisible and unplayable on
 * every page and endpoint, because they all ask the catalog's one visibility decision and
 * Library's playable files. Episodes have the rating of their show; administrators are never
 * limited.
 *
 * @internal
 */
final class AgeLimitTest extends ApiTestCase
{
    /** @var array{id: int, file: int} rated G */
    private array $family;

    /** @var array{id: int, file: int} rated R */
    private array $adult;

    /** @var array{id: int, file: int} without a rating */
    private array $mystery;

    /** @var array{id: int, seasons: array<int, int>, episodes: array<string, int>, files: array<string, int>} rated TV-MA */
    private array $show;

    protected function setUp(): void
    {
        parent::setUp();

        $this->family  = $this->movie('Family Film');
        $this->adult   = $this->movie('Adult Film');
        $this->mystery = $this->movie('Mystery Film');
        $this->show    = $this->show('Grown Show', ['1x1']);
        $this->describe($this->family['id'], ['content_rating' => 'G', 'rating_age' => 0]);
        $this->describe($this->adult['id'], ['content_rating' => 'R', 'rating_age' => 17]);
        $this->describe($this->show['id'], ['content_rating' => 'TV-MA', 'rating_age' => 17]);
    }

    protected function tearDown(): void
    {
        // An administrator's title page builds these with the configuration of this test; later
        // tests must not get them, nor those called directly below.
        foreach (['titleArtwork', 'notifications', 'playableFiles', 'titleReview', 'titleCorrections', 'personLookup', 'metadataProvider'] as $name) {
            Services::resetSingle($name);
        }

        parent::tearDown();
    }

    public function testListsAndSearchShowOnlyWhatTheLimitAllows(): void
    {
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertSame(['Family Film'], $this->names($this->results('movies')));
        $this->assertSame([], $this->names($this->results('shows')));
        $this->assertSame(['Family Film'], $this->names($this->results('search?q=film')));
        $this->assertSame(['Family Film'], array_column($this->read('titles?kind=movie')['data'], 'name'));
        $this->assertSame([], $this->read('titles?kind=show')['data']);
        $this->assertSame(['Family Film'], array_column($this->read('search?q=film')['movies'], 'name'));
        $this->assertSame([], $this->read('search?q=grown')['shows']);
        $this->assertSame([], $this->read('search?q=grown')['episodes']);
        $this->assertSame([$this->family['id']], array_column($this->read('home')['recent'], 'id'));
    }

    public function testATitleAboveTheLimitCannotBeOpenedOrItsEpisodes(): void
    {
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        foreach ([$this->adult['id'], $this->mystery['id'], $this->show['id'], $this->show['seasons'][1], $this->show['episodes']['1x1']] as $id) {
            $this->assertNotFound("titles/{$id}");
            $this->api('GET', "api/v1/titles/{$id}")->assertStatus(404);
        }

        $this->api('GET', "api/v1/titles/{$this->show['id']}/children")->assertStatus(404);
        $this->page("titles/{$this->family['id']}");
        $this->assertSame(0, $this->read("titles/{$this->family['id']}")['min_age']);
    }

    public function testATitleAboveTheLimitCannotBePlayedAndAStreamStopsWhenALimitIsSet(): void
    {
        $this->watchAs($this->ana);
        $running = $this->started($this->adult['file']);
        $this->assertServed($running['url']);

        $this->limit(16, unrated: true);
        $this->watchAs($this->ana);

        // Asked again on every request, like the library.
        $this->assertRefused($running['url']);
        $this->assertProblem($this->play($this->adult['file']), 404, 'not_found');
        $this->assertProblem($this->play($this->show['files']['1x1']), 404, 'not_found');
        $this->started($this->family['file']);
        // Unrated titles are allowed by this limit.
        $this->started($this->mystery['file']);
        $this->assertSame($this->adult['file'], service('playableFiles')->find(new Actor((int) $this->admin->id, true), $this->adult['file'])->id);
    }

    public function testThePictureOfATitleAboveTheLimitIsNotHandedOut(): void
    {
        $poster = $this->picture($this->adult['id'], 'poster');
        $family = $this->picture($this->family['id'], 'poster');
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertNotFound("images/{$poster}");
        $this->visit("images/{$family}")->assertStatus(200);

        $signed = (string) service('titleArtwork')->signed("/images/{$poster}", (int) $this->ana->id);
        $this->assertStringStartsWith('/artwork/', $signed);
        $this->assertRefused($signed);
    }

    public function testACollectionShowsOnlyTheAllowedParts(): void
    {
        $both  = $this->collection('Both', [$this->family['id'], $this->adult['id']]);
        $later = $this->movie('Adult Film Two');
        $this->describe($later['id'], ['content_rating' => 'NC-17', 'rating_age' => 18]);
        $grown = $this->collection('Grown Saga', [$later['id']]);
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertSame(['Family Film'], $this->names($this->page("collections/{$both}")));
        $details = $this->read("collections/{$both}");
        $this->assertSame(1, $details['movies']);
        $this->assertSame([$this->family['id']], array_column($details['items'], 'id'));
        // A collection none of whose movies the member may see is not there.
        $this->assertNotFound("collections/{$grown}");
        $this->api('GET', "api/v1/collections/{$grown}")->assertStatus(404);
        $this->assertSame(['Both'], array_column($this->read('collections')['data'], 'name'));
    }

    public function testPeopleHistoryContinueWatchingAndTheBellLeaveItOut(): void
    {
        $this->actor($this->family['id'], 'Hal Harbor');
        $this->actor($this->adult['id'], 'Hal Harbor');
        $person = (int) $this->db->table('people')->where('name', 'Hal Harbor')->get()->getRow()->id;
        $this->watchAs($this->ana);
        $this->watch($this->adult['file'], 200_000);
        $this->watch($this->family['file'], 200_000);
        service('notifications')->recordAdded($this->films->id);

        $this->limit(12, unrated: true);
        $this->watchAs($this->ana);

        $this->assertSame([$this->family['id']], array_column($this->read("people/{$person}")['titles'], 'id'));
        $this->assertSame(['Family Film'], $this->names($this->page("people/{$person}")));
        $this->assertSame([$this->family['id']], array_column(array_column($this->read('continue-watching')['data'], 'title'), 'id'));
        $this->assertNotContains($this->adult['id'], array_column(array_column($this->read('history')['data'], 'title'), 'id'));
        $this->assertStringNotContainsString('Adult Film', $this->page('history'));
        $this->assertStringNotContainsString('Adult Film', $this->page('/'));
        $this->assertNotContains($this->adult['id'], array_column(array_column($this->read('notifications')['data'], 'title'), 'id'));
        $this->assertContains($this->family['id'], array_column(array_column($this->read('notifications')['data'], 'title'), 'id'));

        // The announcements to ntfy and webhooks are an administrator's and see everything.
        $this->assertContains($this->adult['id'], array_column(array_column(service('notifications')->since(0)['entries'], 'title'), 'id'));
    }

    public function testAListSharedByAnotherAccountLeavesItOut(): void
    {
        $this->watchAs($this->admin);
        $list = $this->json($this->api('POST', 'api/v1/lists', ['name' => 'Evening']))['id'];
        $this->api('PUT', "api/v1/lists/{$list}/items/{$this->family['id']}")->assertStatus(204);
        $this->api('PUT', "api/v1/lists/{$list}/items/{$this->adult['id']}")->assertStatus(204);
        $this->api('PATCH', "api/v1/lists/{$list}", ['shared_with' => [(int) $this->ana->id]])->assertStatus(200);
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertSame(['Family Film'], array_column($this->read("lists/{$list}")['items'], 'name'));
        $this->assertStringNotContainsString('Adult Film', $this->page("lists/{$list}"));
        $this->assertSame(1, $this->read('lists')['shared'][0]['count']);
    }

    public function testTheMemberStatisticsLeaveItOut(): void
    {
        $this->watchAs($this->ana);
        $this->watch($this->adult['file'], 590_000);
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('Adult Film', $this->page('statistics'));
    }

    public function testTheFileListOfALibraryLeavesOutWhatTheLimitHides(): void
    {
        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $page = $this->page("libraries/{$this->films->id}");
        $this->assertStringContainsString('Family Film.mp4', $page);
        $this->assertStringNotContainsString('Adult Film.mp4', $page);
        $this->assertStringNotContainsString('Grown Show', $page);

        $this->assertSame(['Family Film.mp4'], array_column($this->read("libraries/{$this->films->id}")['files']['data'], 'path'));
    }

    public function testUnratedTitlesFollowTheirOwnSwitch(): void
    {
        $this->limit(12, unrated: true);
        $this->watchAs($this->ana);

        $this->assertSame(['Family Film', 'Mystery Film'], $this->names($this->results('movies')));

        $this->limit(12, unrated: false);
        $this->watchAs($this->ana);

        $this->assertSame(['Family Film'], $this->names($this->results('movies')));
    }

    public function testWithoutALimitAndForAdministratorsNothingIsHidden(): void
    {
        $this->watchAs($this->ana);
        $this->assertSame(['Adult Film', 'Family Film', 'Mystery Film'], $this->names($this->results('movies')));

        // Even a limit stored for an administrator's account does nothing.
        $this->db->table('account_access')->where('user_id', (int) $this->admin->id)->update(['max_age' => 0, 'allow_unrated' => 0]);
        $this->watchAs($this->admin);

        $this->assertSame(['Adult Film', 'Family Film', 'Mystery Film'], $this->names($this->results('movies')));
        $this->page("titles/{$this->adult['id']}");
        $this->started($this->adult['file']);
    }

    private function limit(int $age, bool $unrated): void
    {
        $this->db->table('account_access')->where('user_id', (int) $this->ana->id)->update(['max_age' => $age, 'allow_unrated' => $unrated ? 1 : 0]);
        $this->freshServices();
    }
}
