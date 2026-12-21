<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Activity\Services\TitleMark;
use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Like and dislike on the page of a movie, a show and a person (docs/UI-UX.md).
 *
 * @internal
 */
final class TasteButtonsTest extends BrowseTestCase
{
    private function profile(): int
    {
        return $this->profiles[(int) $this->ana->id]->id;
    }

    /** @return array{id: int, file: int} */
    private function matchedMovie(string $name, int $tmdbId): array
    {
        $movie = $this->movie($name);
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => $tmdbId]);

        return $movie;
    }

    public function testAMatchedMovieOffersLikeAndDislike(): void
    {
        $movie = $this->matchedMovie('Matrix', 603);
        $this->watchAs($this->ana);

        $page = $this->page('titles/' . $movie['id']);
        $this->assertStringContainsString('action="/titles/' . $movie['id'] . '/taste"', $page);
        $this->assertStringContainsString(lang('Browse.taste.like'), $page);
        $this->assertStringContainsString(lang('Browse.taste.dislike'), $page);

        $this->submit('titles/' . $movie['id'] . '/taste', ['value' => 'like'])->assertRedirectTo('/titles/' . $movie['id'] . '#actions');

        $this->assertSame(TitleMark::Like, service('tasteMarks')->titleMark($this->profile(), 'movie', 603));
        $this->assertMatchesRegularExpression('/name="value" value="none">\s*<button[^>]*aria-pressed="true"/', $this->page('titles/' . $movie['id']));
    }

    public function testAMatchedShowIsMarkedAsAShow(): void
    {
        $show = $this->show('Dark', ['1x1']);
        $this->describe($show['id'], ['metadata_status' => 'matched', 'tmdb_id' => 70523]);
        $this->watchAs($this->ana);

        $this->submit('titles/' . $show['id'] . '/taste', ['value' => 'dislike'])->assertRedirect();

        $this->assertSame(TitleMark::Dislike, service('tasteMarks')->titleMark($this->profile(), 'show', 70523));
    }

    public function testPressingTheActiveButtonClearsIt(): void
    {
        $movie = $this->matchedMovie('Matrix', 603);
        $this->watchAs($this->ana);

        $this->submit('titles/' . $movie['id'] . '/taste', ['value' => 'like']);
        $this->submit('titles/' . $movie['id'] . '/taste', ['value' => 'none']);

        $this->assertNull(service('tasteMarks')->titleMark($this->profile(), 'movie', 603));
    }

    public function testAnUnmatchedTitleHasNoButtons(): void
    {
        $movie = $this->movie('Unknown');
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('/taste"', $this->page('titles/' . $movie['id']));
        $this->assertSubmitNotFound('titles/' . $movie['id'] . '/taste', ['value' => 'like']);
    }

    public function testATitleTheAccountCannotSeeIs404(): void
    {
        $movie = $this->movie('Hidden', $this->bobs);
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 604]);
        $this->watchAs($this->ana);

        $this->assertSubmitNotFound('titles/' . $movie['id'] . '/taste', ['value' => 'like']);
        $this->assertSame([], service('tasteMarks')->titleMarks($this->profile()));
    }

    public function testAnEpisodeIs404(): void
    {
        $show = $this->show('Dark', ['1x1']);
        $this->describe($show['id'], ['metadata_status' => 'matched', 'tmdb_id' => 70523]);
        $this->watchAs($this->ana);

        $this->assertSubmitNotFound('titles/' . $show['episodes']['1x1'] . '/taste', ['value' => 'like']);
    }

    public function testAnUnknownValueIs404(): void
    {
        $movie = $this->matchedMovie('Matrix', 603);
        $this->watchAs($this->ana);

        $this->assertSubmitNotFound('titles/' . $movie['id'] . '/taste', ['value' => 'love']);
    }

    public function testAPersonCanBeLiked(): void
    {
        $movie = $this->matchedMovie('Matrix', 603);
        $this->actor($movie['id'], 'Keanu Reeves');
        $person = $this->db->table('people')->where('name', 'Keanu Reeves')->get()->getRowArray();
        $this->watchAs($this->ana);

        $this->assertStringContainsString('action="/people/' . $person['id'] . '/taste"', $this->page('people/' . $person['id']));
        $this->submit('people/' . $person['id'] . '/taste', ['value' => 'like'])->assertRedirectTo('/people/' . $person['id']);

        $this->assertSame(TitleMark::Like, service('tasteMarks')->personMark($this->profile(), (int) $person['tmdb_id']));
    }

    public function testAPersonNoneOfWhoseTitlesTheAccountMaySeeIs404(): void
    {
        $movie = $this->movie('Hidden', $this->bobs);
        $this->describe($movie['id'], ['metadata_status' => 'matched', 'tmdb_id' => 604]);
        $this->actor($movie['id'], 'Somebody Else');
        $person = $this->db->table('people')->where('name', 'Somebody Else')->get()->getRowArray();
        $this->watchAs($this->ana);

        $this->assertSubmitNotFound('people/' . $person['id'] . '/taste', ['value' => 'like']);
    }
}
