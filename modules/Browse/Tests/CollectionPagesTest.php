<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Collections of movies (BRW-08): listed with the movies of them an account may
 * see, found by name, and part of the navigation. Movies stay in their own list.
 *
 * @internal
 */
final class CollectionPagesTest extends BrowseTestCase
{
    public function testEveryPageNeedsAProfileOfASignedInAccount(): void
    {
        $this->visit('collections')->assertRedirectTo(site_url('login'));

        $this->actingAs($this->ana);
        $this->visit('collections')->assertRedirectTo(site_url('profiles'));
    }

    public function testAnAccountSeesOnlyCollectionsWithAMovieItsLibrariesHold(): void
    {
        [$first, $second] = $this->trilogy('Saga');
        $other            = $this->movie('Hard Day', $this->bobs);
        $this->collection('Saga Collection', [$first['id'], $second['id']]);
        $foreign = $this->collection('Hard Collection', [$other['id']]);

        $this->watchAs($this->ana);
        $this->assertSame(['Saga Collection'], $this->names($this->results('collections')));
        $this->assertNotFound("collections/{$foreign}");

        $this->watchAs($this->bob);
        $this->assertSame(['Hard Collection'], $this->names($this->results('collections')));
        $this->assertNotFound('collections/' . $this->db->table('collections')->where('name', 'Saga Collection')->get()->getRowArray()['id']);

        // An administrator may see every library, so every collection.
        $this->watchAs($this->admin);
        $this->assertSame(['Hard Collection', 'Saga Collection'], $this->names($this->results('collections')));
    }

    public function testACollectionWhoseMoviesHaveNoFileIsNotThere(): void
    {
        [$first, $second] = $this->trilogy('Saga');
        $id               = $this->collection('Saga Collection', [$first['id'], $second['id']]);
        $this->db->table('title_files')->whereIn('title_id', [$first['id'], $second['id']])->delete();
        $this->watchAs($this->ana);

        $this->assertSame([], $this->names($this->results('collections')));
        $this->assertNotFound("collections/{$id}");
    }

    public function testACollectionListsOnlyTheMoviesTheLibraryHasInOrderOfRelease(): void
    {
        [$one, $two, $three] = $this->trilogy('Saga');
        $id                  = $this->collection('Saga Collection', [$one['id'], $two['id'], $three['id']]);
        // Not in the library: its file is gone from the catalog.
        $this->db->table('title_files')->where('title_id', $two['id'])->delete();
        $this->watchAs($this->ana);

        $page = $this->page("collections/{$id}");
        $this->assertSame(['Saga', 'Saga III'], $this->names($page));
        $this->assertStringContainsString(esc(lang('Browse.collection.parts', [2])), $this->results('collections'));
        $this->assertStringNotContainsString('Saga II<', $page);
    }

    public function testTheMoviesOfACollectionComeInReleaseOrderNotByName(): void
    {
        $late   = $this->movie('Alpha');
        $early  = $this->movie('Zulu');
        $middle = $this->movie('Mike');
        $this->describe($late['id'], ['release_date' => '2020-05-01', 'year' => 2020]);
        $this->describe($early['id'], ['release_date' => '1999-05-01', 'year' => 1999]);
        $this->describe($middle['id'], ['release_date' => '2005-05-01', 'year' => 2005]);
        $id = $this->collection('Letters', [$late['id'], $early['id'], $middle['id']]);
        $this->watchAs($this->ana);

        $this->assertSame(['Zulu', 'Mike', 'Alpha'], $this->names($this->page("collections/{$id}")));
    }

    public function testProgressShowsOnTheCardsAndThePageGoesOnWithTheNextMovie(): void
    {
        [$one, $two, $three] = $this->trilogy('Saga');
        $id                  = $this->collection('Saga Collection', [$one['id'], $two['id'], $three['id']], 'Three films <b>in one</b>.');
        $this->watchAs($this->ana);

        $page = $this->page("collections/{$id}");
        $this->assertStringContainsString(esc(lang('Browse.collection.playNext', ['Saga'])), $page);
        $this->assertStringContainsString('href="/play/' . $one['file'] . '"', $page);
        $this->assertStringContainsString(esc(lang('Browse.collection.watchedOf', [0, 3])), $page);
        // Text of a source is shown as text.
        $this->assertStringContainsString('Three films &lt;b&gt;in one&lt;/b&gt;.', $page);
        $this->assertStringNotContainsString('<b>in one</b>', $page);

        $this->watch($one['file'], 590_000);
        $this->watch($two['file'], 200_000);

        $page = $this->page("collections/{$id}");
        $this->assertStringContainsString(esc(lang('Browse.collection.resume', ['Saga II'])), $page);
        $this->assertStringContainsString('href="/play/' . $two['file'] . '"', $page);
        $this->assertStringContainsString(esc(lang('Browse.collection.watchedOf', [1, 3])), $page);

        $list = $this->results('collections');
        $this->assertStringContainsString(esc(lang('Browse.collection.parts', [3]) . ' · ' . lang('Browse.collection.left', [2])), $list);

        $this->watch($two['file'], 590_000);
        $this->watch($three['file'], 590_000);

        $page = $this->page("collections/{$id}");
        $this->assertStringNotContainsString(esc(lang('Browse.collection.playNext', ['Saga'])), $page);
        $this->assertStringNotContainsString('btn-lg', $page);
        $list = $this->results('collections');
        $this->assertStringContainsString(esc(lang('Browse.watched')), $list);
        $this->assertStringNotContainsString(esc(lang('Browse.collection.left', [0])), $list);
    }

    public function testMoviesStayInTheirListAndLeadToTheirCollection(): void
    {
        [$one, $two] = $this->trilogy('Saga');
        $alone       = $this->movie('Alone');
        $id          = $this->collection('Saga Collection', [$one['id'], $two['id']]);
        $this->watchAs($this->ana);

        $this->assertSame(['Alone', 'Saga', 'Saga II', 'Saga III'], $this->names($this->results('movies')));

        $page = $this->page("titles/{$two['id']}");
        $this->assertStringContainsString('href="/collections/' . $id . '"', $page);
        $this->assertStringContainsString(esc(lang('Browse.collection.partOf', ['Saga Collection'])), $page);
        $this->assertStringNotContainsString('/collections/', $this->page("titles/{$alone['id']}"));
    }

    public function testSearchFindsCollectionsByNameForgivingAccentsAndTypos(): void
    {
        [$one, $two] = $this->trilogy('Saga');
        $this->collection('Colecția Nașul', [$one['id'], $two['id']]);
        $this->watchAs($this->ana);

        foreach (['nasul', 'NAȘUL', 'colectia', 'nasull'] as $text) {
            $html = $this->results('search?q=' . rawurlencode($text));
            $this->assertStringContainsString('id="found-collections"', $html, $text);
            $this->assertContains('Colecția Nașul', $this->names($html), $text);
        }

        $this->assertStringNotContainsString('found-collections', $this->results('search?q=zzzzzz'));

        $this->watchAs($this->bob);
        $this->assertStringNotContainsString('found-collections', $this->results('search?q=nasul'));
    }

    public function testTheListIsFilteredByNameAndPaged(): void
    {
        foreach (['Alpha Saga', 'Beta Saga', 'Gamma Tale'] as $name) {
            $this->collection($name, [$this->movie($name)['id']]);
        }

        $this->watchAs($this->ana);

        $this->assertSame(['Alpha Saga', 'Beta Saga', 'Gamma Tale'], $this->names($this->results('collections')));
        $this->assertSame(['Alpha Saga', 'Beta Saga'], $this->names($this->results('collections?q=saga')));
        $this->assertSame([], $this->names($this->results('collections?q=nothing')));
        $this->assertStringContainsString(esc(lang('Browse.list.noResults')), $this->results('collections?q=nothing'));
        $this->assertSame(['Alpha Saga', 'Beta Saga', 'Gamma Tale'], $this->names($this->results('collections?page=9&q=')));
    }

    public function testAnEmptyListSaysSoAndTheNavigationLeadsThere(): void
    {
        $this->watchAs($this->ana);

        $page = $this->page('collections');
        $this->assertStringContainsString(esc(lang('Browse.collection.empty')), $page);

        // Top bar and bottom bar, on every page.
        $this->assertSame(2, substr_count($this->page('movies'), 'href="/collections"'));
        $this->assertStringContainsString('aria-current="page"', substr($page, (int) strpos($page, 'href="/collections"')));
    }

    public function testTheCollectionPagesSpeakBothLanguages(): void
    {
        [$one, $two] = $this->trilogy('Saga');
        $id          = $this->collection('Saga Collection', [$one['id'], $two['id']]);
        $this->db->table('profiles')->where('id', $this->profiles[(int) $this->ana->id]->id)->update(['locale' => 'ro']);
        $this->watchAs($this->ana);

        $list = $this->page('collections');
        $this->assertStringContainsString('Colecții', $list);
        $this->assertStringContainsString('2 filme', $list);
        $this->assertStringContainsString('Face parte din', $this->page("titles/{$one['id']}"));
        $this->assertStringContainsString('Redați următorul: Saga', $this->page("collections/{$id}"));
    }

    public function testACollectionPictureIsTheOneStoredForIt(): void
    {
        [$one] = $this->trilogy('Saga');
        $id    = $this->collection('Saga Collection', [$one['id']]);
        $this->db->table('images')->insert([
            'collection_id' => $id, 'kind' => 'poster', 'remote_path' => '/c.jpg',
            'local_name' => 'artwork/aa/' . str_repeat('a', 64) . '.jpg', 'fetched_at' => '2026-12-01 00:00:00+00',
        ]);
        $imageId = (int) $this->db->insertID();
        $this->watchAs($this->ana);

        foreach (['collections', "collections/{$id}"] as $path) {
            $this->assertStringContainsString('src="/images/' . $imageId . '"', html_entity_decode($this->page($path), ENT_QUOTES | ENT_HTML5), $path);
        }
    }

    /**
     * Three movies of one series, a year apart, as TMDB dates them.
     *
     * @return list<array{id: int, file: int}> in release order
     */
    private function trilogy(string $name): array
    {
        $movies = [];

        foreach ([[$name, 1972], [$name . ' II', 1974], [$name . ' III', 1990]] as [$title, $year]) {
            $movie = $this->movie($title);
            $this->describe($movie['id'], ['year' => $year, 'release_date' => $year . '-06-01']);
            $movies[] = $movie;
        }

        return $movies;
    }
}
