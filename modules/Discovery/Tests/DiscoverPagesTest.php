<?php

declare(strict_types=1);

namespace Modules\Discovery\Tests;

use Modules\Activity\Services\TitleMark;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Tests\Support\FakeTmdb;

/**
 * The Discover, Wanted and Hidden pages, their buttons, the covers and the Home row
 * (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §10).
 *
 * @internal
 */
final class DiscoverPagesTest extends BrowseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Sets a token and answers in place of TMDB until tearDown().
        new FakeTmdb($this->media->path . '/cache');
    }

    protected function tearDown(): void
    {
        FakeTmdb::reset();

        parent::tearDown();
    }

    private function profile(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    private function known(int $tmdbId, string $name, array $genres = [28]): void
    {
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, $tmdbId, $name, '2003-05-15', '/p' . $tmdbId . '.jpg', 'About ' . $name . '.', $genres, 7.1, 12694, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }

    /** Ana watched The Matrix, with Keanu Reeves; TMDB recommends two titles beside it. */
    private function suggested(): void
    {
        $movie = $this->movie('The Matrix');
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 603]);
        $this->actor($movie['id'], 'Keanu Reeves');
        $this->db->table('title_recommendations')->insertBatch([
            ['title_id' => $movie['id'], 'tmdb_id' => 604, 'position' => 0],
            ['title_id' => $movie['id'], 'tmdb_id' => 605, 'position' => 1],
        ]);
        $this->known(604, 'The Matrix Reloaded');
        $this->known(605, 'The Matrix Revolutions');
        service('watchProgress')->markWatched($this->actorOf($this->ana), $this->profile(), $movie['id']);
        service('suggestionBuilder')->build($this->actorOf($this->ana), $this->profile());
        $this->watchAs($this->ana);
    }

    private function mark(int $tmdbId, string $action): \CodeIgniter\Test\TestResponse
    {
        return $this->submit('suggestions/mark', ['kind' => 'movie', 'tmdb_id' => (string) $tmdbId, 'action' => $action, 'from' => '/suggestions']);
    }

    public function testThePageListsSuggestionsWithTheirReason(): void
    {
        $this->suggested();
        $this->db->table('tmdb_candidates')->where('tmdb_id', 604)->update(['imdb_id' => 'tt0234215']);

        $page = $this->page('suggestions');

        $this->assertStringContainsString('The Matrix Reloaded', $page);
        // Watched, not liked: the page says so.
        $this->assertStringContainsString(esc(lang('Discovery.section.watched', ['The Matrix'])), $page);
        $this->assertStringContainsString('Because you watched The Matrix', $page);
        $this->assertStringContainsString('https://www.themoviedb.org/movie/604', $page);
        $this->assertStringContainsString('https://www.imdb.com/title/tt0234215/', $page);
        $this->assertStringNotContainsString('https://www.imdb.com/title/tt', substr($page, (int) strpos($page, 'id="s-movie-605"')));
        $this->assertStringContainsString('id="s-movie-605"', $page);
    }

    public function testEachButtonRemovesTheSuggestion(): void
    {
        $this->suggested();

        $this->mark(604, 'want')->assertRedirectTo('/suggestions');
        $this->assertStringNotContainsString('id="s-movie-604"', $this->page('suggestions'));
        $this->assertStringContainsString('The Matrix Reloaded', $this->page('suggestions/wanted'));

        $this->mark(605, 'liked')->assertRedirect();
        $this->assertSame(TitleMark::Like, service('tasteMarks')->titleMark($this->profile(), 'movie', 605));
        $page = $this->page('suggestions');
        $this->assertStringNotContainsString('id="s-movie-605"', $page);
        $this->assertStringContainsString(esc(lang('Discovery.done.liked', ['The Matrix Revolutions'])), $page);
        $this->assertStringContainsString('name="action" value="restore"', $page);
        $this->assertStringContainsString('The Matrix Revolutions', $this->page('suggestions/hidden'));
    }

    public function testHideAndDislikeAreKept(): void
    {
        $this->suggested();

        $this->mark(604, 'hide');
        $this->mark(605, 'disliked');

        $this->assertSame(TitleMark::Hidden, service('tasteMarks')->titleMark($this->profile(), 'movie', 604));
        $this->assertSame(TitleMark::Dislike, service('tasteMarks')->titleMark($this->profile(), 'movie', 605));
    }

    public function testRestoreAndUnwantUndo(): void
    {
        $this->suggested();
        $this->mark(604, 'hide');
        $this->mark(605, 'want');

        $this->mark(604, 'restore');
        $this->mark(605, 'unwant');

        $page = $this->page('suggestions');
        $this->assertStringContainsString('id="s-movie-604"', $page);
        $this->assertStringContainsString('id="s-movie-605"', $page);
    }

    public function testAnIdNeverShownCannotBeMarked(): void
    {
        $this->suggested();

        $this->assertSubmitNotFound('suggestions/mark', ['kind' => 'movie', 'tmdb_id' => '999999', 'action' => 'want']);
        $this->assertSubmitNotFound('suggestions/mark', ['kind' => 'episode', 'tmdb_id' => '604', 'action' => 'want']);
        $this->assertSubmitNotFound('suggestions/mark', ['kind' => 'movie', 'tmdb_id' => '604', 'action' => 'delete']);
        $this->assertSame([], service('tasteMarks')->wanted($this->profile()));
    }

    public function testTheCoverIsServedOnlyForTheAccountsOwnCandidates(): void
    {
        $this->suggested();
        // Already in the server's cache: nothing is downloaded.
        $cache = WRITEPATH . 'cache/tmdb-posters';
        is_dir($cache) || mkdir($cache, 0775, true);
        file_put_contents($cache . '/p604.jpg', "\xFF\xD8\xFF\xE0 cover");

        $cover = $this->visit('suggestions/cover/movie/604/p604.jpg');
        $cover->assertStatus(200);
        $cover->assertHeader('Content-Type', 'image/jpeg');
        $this->assertNotFound('suggestions/cover/movie/604/p605.jpg');
        $this->assertNotFound('suggestions/cover/movie/999/p604.jpg');

        $this->watchAs($this->bob);
        $this->assertNotFound('suggestions/cover/movie/604/p604.jpg');
    }

    public function testWithoutAListThePageQueuesABuildAndSaysSo(): void
    {
        $this->watchAs($this->ana);

        $page = $this->page('suggestions');

        $this->assertStringContainsString(esc(lang('Discovery.preparing')), $page);
        $this->assertSame(1, $this->db->table('jobs')->where('type', 'build_suggestions')->countAllResults());
    }

    public function testWithoutATokenThePageSaysTmdbIsNotSetUp(): void
    {
        FakeTmdb::reset();
        $this->watchAs($this->ana);

        $this->assertStringContainsString(esc(lang('Discovery.noTmdb')), $this->page('suggestions'));
    }

    public function testTheFilterShowsOneKind(): void
    {
        $this->suggested();

        $this->assertStringNotContainsString('id="s-movie-604"', $this->page('suggestions?kind=show'));
        $this->assertStringContainsString('id="s-movie-604"', $this->page('suggestions?kind=movie'));
    }

    public function testHomeEndsWithTheDiscoverRow(): void
    {
        $this->suggested();

        $home = $this->page('/');

        $this->assertStringContainsString('id="row-discover"', $home);
        $this->assertStringContainsString('/suggestions#s-movie-604', $home);
        $this->assertGreaterThan((int) strrpos($home, 'id="row-recent"'), (int) strpos($home, 'id="row-discover"'));
        $this->assertStringContainsString('href="/suggestions"', $home);
    }

    public function testALikedTitleIsNamedAsLiked(): void
    {
        $this->suggested();
        service('tasteMarks')->markTitle($this->profile(), 'movie', 603, TitleMark::Like);
        service('suggestionBuilder')->build($this->actorOf($this->ana), $this->profile());

        $this->assertStringContainsString('Because you liked The Matrix', $this->page('suggestions'));
    }

    public function testHomeQueuesTheFirstBuild(): void
    {
        $this->movie('Lonely');
        $this->watchAs($this->ana);

        $this->page('/');

        $this->assertSame(1, $this->db->table('jobs')->where('type', 'build_suggestions')->countAllResults());
    }

    public function testHomeHasNoDiscoverRowWithoutSuggestions(): void
    {
        $this->movie('Lonely');
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('id="row-discover"', $this->page('/'));
    }

    public function testTheWantedPageSaysTheAdministratorSeesIt(): void
    {
        $this->suggested();
        $this->mark(604, 'want');

        $page = $this->page('suggestions/wanted');

        $this->assertStringContainsString(esc(lang('Discovery.wanted.adminSees')), $page);
        $this->assertStringContainsString('name="action" value="unwant"', $page);
    }

    public function testTheAccountMenuLeadsToDiscover(): void
    {
        $this->suggested();

        $this->assertMatchesRegularExpression('#<a class="dropdown-item" href="(?:/|&\#x2F;)suggestions">' . lang('Discovery.title') . '</a>#', $this->page('history'));
    }

    /** Suggestions are titles the server does not have, of any rating: a member with an age limit gets none (PRO-05). */
    public function testAMemberWithAnAgeLimitHasNoDiscover(): void
    {
        $this->suggested();
        $this->mark(604, 'want');
        $this->db->table('account_access')->where('user_id', (int) $this->ana->id)->update(['max_age' => 16, 'allow_unrated' => 1]);

        $this->assertNotFound('suggestions');
        $this->assertNotFound('suggestions/wanted');
        $this->assertNotFound('suggestions/hidden');
        $this->assertNotFound('suggestions/cover/movie/605/p605.jpg');
        $this->assertSame(404, $this->statusOf(fn () => $this->mark(605, 'hide')));

        $home = $this->page('/');
        $this->assertStringNotContainsString('id="row-discover"', $home);
        $this->assertStringNotContainsString('suggestions', $this->page('history'));
    }

    private function statusOf(callable $request): int
    {
        try {
            return $request()->response()->getStatusCode();
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            return 404;
        }
    }
}
