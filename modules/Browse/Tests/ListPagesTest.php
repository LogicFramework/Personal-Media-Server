<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * The movie and show lists: sorting, filters, views and pages (BRW-03, BRW-04,
 * BRW-06), always within the libraries the account sees (LIB-11, LIB-13).
 *
 * @internal
 */
final class ListPagesTest extends BrowseTestCase
{
    public function testListsSortByEveryOrderAndTurnItAround(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $cedar = $this->movie('Cedar');
        $this->describe($amber['id'], ['year' => 1999, 'rating' => 5.0, 'added_at' => '2026-03-01 00:00:00+00']);
        $this->describe($birch['id'], ['year' => 2020, 'rating' => null, 'added_at' => '2026-01-01 00:00:00+00']);
        $this->describe($cedar['id'], ['year' => 2005, 'rating' => 8.5, 'added_at' => '2026-02-01 00:00:00+00']);
        $this->watchAs($this->ana);
        $this->watch($birch['file'], 200_000);
        $this->watch($amber['file'], 200_000);

        foreach (
            [
                'movies'                           => ['Amber', 'Birch', 'Cedar'],
                'movies?reverse=1'                 => ['Cedar', 'Birch', 'Amber'],
                'movies?sort=year'                 => ['Birch', 'Cedar', 'Amber'],
                'movies?sort=year&reverse=1'       => ['Amber', 'Cedar', 'Birch'],
                'movies?sort=added'                => ['Amber', 'Cedar', 'Birch'],
                'movies?sort=rating'               => ['Cedar', 'Amber', 'Birch'],
                'movies?sort=played'               => ['Amber', 'Birch', 'Cedar'],
                'movies?sort=played&reverse=1'     => ['Birch', 'Amber', 'Cedar'],
                'movies?sort=nonsense&year=soon'   => ['Amber', 'Birch', 'Cedar'],
            ] as $path => $expected
        ) {
            $this->assertSame($expected, $this->names($this->results($path)), $path);
        }
    }

    public function testListsFilterByStateYearGenreNameAndLibrary(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $cedar = $this->movie('Cedar');
        $this->describe($cedar['id'], ['year' => 2015]);
        $drama = $this->genre($birch['id'], 'Drama');
        $this->genre($cedar['id'], 'Drama');
        $other = $this->movie('Dune', $this->bobs);
        $this->genre($other['id'], 'Western');
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 590_000);
        $this->watch($birch['file'], 200_000);

        foreach (
            [
                'movies?state=watched'                    => ['Amber'],
                'movies?state=partial'                    => ['Birch'],
                'movies?state=unwatched'                  => ['Cedar'],
                'movies?year=2015'                        => ['Cedar'],
                "movies?genre={$drama}"                   => ['Birch', 'Cedar'],
                "movies?genre={$drama}&state=partial"     => ['Birch'],
                'movies?q=ced'                            => ['Cedar'],
                "movies?library={$this->films->id}"       => ['Amber', 'Birch', 'Cedar'],
                // Another account's library is no filter that opens it.
                "movies?library={$this->bobs->id}"        => [],
            ] as $path => $expected
        ) {
            $this->assertSame($expected, $this->names($this->results($path)), $path);
        }

        // Nor do its genres, years or name show in the choices.
        $html = $this->page('movies');
        $this->assertStringContainsString('Drama', $html);
        $this->assertStringNotContainsString('Western', $html);
        $this->assertStringNotContainsString('Dune', $html);
        $this->assertStringNotContainsString($this->bobs->name, $html);

        // A renamed title keeps its old genre rows until metadata is current again.
        $this->describe($cedar['id'], ['metadata_status' => 'pending']);
        $this->assertSame(['Birch'], $this->names($this->results("movies?genre={$drama}")));
    }

    public function testShowsFilterByTheDerivedState(): void
    {
        $done    = $this->show('Done', ['1x1']);
        $started = $this->show('Going', ['1x1', '1x2']);
        $this->show('New', ['1x1']);
        $this->watchAs($this->ana);
        $this->watch($done['files']['1x1'], 590_000);
        $this->watch($started['files']['1x1'], 590_000);

        $this->assertSame(['Done'], $this->names($this->results('shows?state=watched')));
        $this->assertSame(['Going'], $this->names($this->results('shows?state=partial')));
        $this->assertSame(['New'], $this->names($this->results('shows?state=unwatched')));
        $this->assertStringContainsString(lang('Browse.episodesLeft', [1]), $this->results('shows?state=partial'));
    }

    public function testStatesBelongToTheSelectedProfile(): void
    {
        $amber  = $this->movie('Amber');
        $second = $this->createProfile($this->ana, 'Second')->id;
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 590_000);

        $this->assertSame(['Amber'], $this->names($this->results('movies?state=watched')));
        $this->select($this->ana, $second);
        $this->assertSame([], $this->names($this->results('movies?state=watched')));
        $this->assertSame(['Amber'], $this->names($this->results('movies?state=unwatched')));
    }

    public function testTheListViewShowsDetailAndAQuickPlay(): void
    {
        $amber = $this->movie('Amber');
        $this->watchAs($this->ana);

        $rows = $this->results('movies?view=list');
        $this->assertStringContainsString('pms-line', $rows);
        $this->assertStringContainsString('1080p', $rows);
        $this->assertStringContainsString(lang('Catalog.minutes', [10]), $rows);
        $this->assertStringContainsString('href="/play/' . $amber['file'] . '"', $rows);
        $this->assertStringContainsString('view=grid', $rows);
        $this->assertStringContainsString('pms-grid', $this->results('movies?view=grid'));

        // The profile's choice, unless the address says otherwise.
        $this->db->table('profiles')->where('id', $this->profiles[(int) $this->ana->id]->id)->update(['view_mode' => 'list']);
        $this->assertStringContainsString('pms-line', $this->results('movies'));
    }

    public function testLongListsArePagedAndKeepTheirFilters(): void
    {
        for ($i = 1; $i <= 65; $i++) {
            $this->movie(sprintf('Zeta %03d', $i));
        }

        $this->watchAs($this->ana);

        $first = $this->results('movies?state=unwatched');
        $this->assertCount(60, $this->names($first));
        $this->assertStringContainsString('movies?state=unwatched&amp;page=2', $first);
        $this->assertSame(
            ['Zeta 061', 'Zeta 062', 'Zeta 063', 'Zeta 064', 'Zeta 065'],
            $this->names($this->results('movies?state=unwatched&page=2')),
        );
        $this->assertCount(5, $this->names($this->results('movies?page=900')));
        // Above a whole collection of several pages stands a short row of the newest.
        $this->assertStringContainsString('id="row-recent"', $this->page('movies'));
        $this->assertStringNotContainsString('id="row-recent"', $this->page('movies?state=unwatched'));
        $this->assertStringNotContainsString('id="row-recent"', $this->page('movies?page=2'));
    }

    public function testTitlesOfADisabledLibraryStayOnlyForThoseWhoManageIt(): void
    {
        $this->movie('Amber');
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);

        $this->watchAs($this->admin);
        $this->assertSame(['Amber'], $this->names($this->results('movies')));
        // Nothing plays from it, so the home page does not offer it.
        $this->assertStringNotContainsString('Amber', $this->page('/'));

        $this->watchAs($this->bob);
        $this->assertSame([], $this->names($this->results('movies')));
    }
}
