<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Services\HomeContent;
use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Library\Services\Actor;

/**
 * The genre rows of the home page: the most common genres, only titles the account may see.
 *
 * @internal
 */
final class HomeGenreRowsTest extends BrowseTestCase
{
    public function testTheHomePageShowsARowForEachCommonGenre(): void
    {
        $drama = 0;

        foreach (['Amber', 'Birch', 'Cedar', 'Dune'] as $name) {
            $drama = $this->genre($this->movie($name)['id'], 'Drama');
        }

        // Too few titles for a row of its own.
        $western = $this->genre($this->movie('Elm')['id'], 'Western');
        // Not given to this account: its titles and genre count for nothing.
        foreach (['Fern', 'Gorse', 'Heath', 'Ivy'] as $name) {
            $this->genre($this->movie($name, $this->bobs)['id'], 'Comedy');
        }

        $this->watchAs($this->ana);
        $page = $this->page('/');

        $this->assertStringContainsString('id="row-genre-' . $drama . '"', $page);
        $this->assertStringNotContainsString('id="row-genre-' . $western . '"', $page);
        $this->assertStringNotContainsString('Comedy', $page);
        $this->assertStringContainsString('/movies?genre=' . $drama, $page);
        $this->assertStringContainsString('/shows?genre=' . $drama, $page);

        $account = (int) $this->ana->id;
        $rows    = service('homeContent')->genreRows(new Actor($account, false), $this->profiles[$account]->id);

        $this->assertSame(['Drama'], array_column($rows, 'name'));
        $this->assertEqualsCanonicalizing(['Amber', 'Birch', 'Cedar', 'Dune'], array_map(static fn ($card): string => $card->name, $rows[0]['cards']));
        $this->assertLessThanOrEqual(HomeContent::GENRE_ROWS, count($rows));
    }

    public function testGenresWithExactlyTheSameTitlesShareARow(): void
    {
        $action = $war = $crime = 0;

        foreach (['Amber', 'Birch', 'Cedar', 'Dune'] as $name) {
            $id     = $this->movie($name)['id'];
            $action = $this->genre($id, 'Action');
            $war    = $this->genre($id, 'War');
            $crime  = $this->genre($id, 'Crime');
        }

        // One title more: Crime is not the same choice as the other two.
        $this->genre($this->movie('Elm')['id'], 'Crime');

        $account = (int) $this->ana->id;
        $rows    = service('homeContent')->genreRows(new Actor($account, false), $this->profiles[$account]->id);

        $this->assertSame(['Crime', 'Action · War'], array_column($rows, 'name'));
        $this->assertSame([$crime, $action], array_column($rows, 'id'));

        $this->watchAs($this->ana);
        $page = $this->page('/');

        $this->assertStringContainsString('Action · War', $page);
        $this->assertStringNotContainsString('row-genre-' . $war, $page);
    }

    public function testWithoutGenresThereAreNoGenreRows(): void
    {
        $this->movie('Amber');
        $this->watchAs($this->ana);

        $this->assertStringNotContainsString('row-genre-', $this->page('/'));
    }
}
