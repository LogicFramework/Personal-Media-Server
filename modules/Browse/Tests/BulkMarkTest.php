<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Marking several titles at once from a list in selection mode.
 *
 * @internal
 */
final class BulkMarkTest extends BrowseTestCase
{
    public function testAListInSelectionModeHasACheckboxPerTitle(): void
    {
        $movie = $this->movie('Amber');
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('name="ids[]"', $this->page('movies'));
        $this->assertStringContainsString('name="ids[]" value="' . $movie['id'] . '"', $this->page('movies?select=1&view=list'));
    }

    public function testSelectedShowsAndMoviesAreMarkedWatchedAndBack(): void
    {
        $show  = $this->show('Lighthouse', ['1x1', '1x2', '2x1']);
        $movie = $this->movie('Amber');
        $this->watchAs($this->ana);

        $this->submit('shows/watched', ['ids' => [(string) $show['id']], 'value' => '1'])
            ->assertRedirectTo(site_url('shows?select=1'));
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [3, 3]), $this->page("titles/{$show['id']}"));
        // The other list is not touched through this one.
        $this->submit('shows/watched', ['ids' => [(string) $movie['id']], 'value' => '1']);
        $this->assertStringNotContainsString($this->movieTile($movie['id']), $this->results('movies?state=watched'));

        $this->submit('movies/watched', ['ids' => [(string) $movie['id']], 'value' => '1']);
        $this->assertStringContainsString($this->movieTile($movie['id']), $this->results('movies?state=watched'));
        // Watched titles stay in the gallery.
        $this->assertStringContainsString($this->movieTile($movie['id']), $this->results('movies'));

        $this->submit('shows/watched', ['ids' => [(string) $show['id']], 'value' => '0']);
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [0, 3]), $this->page("titles/{$show['id']}"));
    }

    public function testATitleOfALibraryTheAccountCannotSeeIsLeftAlone(): void
    {
        $movie = $this->movie('Amber');
        // Bob has a library of his own and does not see this one.
        $this->watchAs($this->bob);

        $this->submit('movies/watched', ['ids' => [(string) $movie['id']], 'value' => '1']);

        $this->dontSeeInDatabase('playback_progress', ['title_id' => $movie['id']]);
    }

    private function movieTile(int $id): string
    {
        return 'href="/titles/' . $id . '"';
    }
}
