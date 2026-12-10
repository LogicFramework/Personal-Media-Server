<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Home, movie and show pages with the profile's state (docs/UI-UX.md).
 *
 * @internal
 */
final class TitlePagesTest extends BrowseTestCase
{
    public function testEveryPageNeedsAProfileOfASignedInAccount(): void
    {
        $movie = $this->movie('Amber');

        foreach (['/', 'movies', 'shows', 'search', 'history', "titles/{$movie['id']}"] as $path) {
            $this->visit($path)->assertRedirectTo(site_url('login'));
        }

        $this->actingAs($this->ana);

        foreach (['/', 'search', 'history', "titles/{$movie['id']}"] as $path) {
            $this->visit($path)->assertRedirectTo(site_url('profiles'));
        }
    }

    public function testHomeShowsWhatToContinueAndWhatIsNew(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $show  = $this->show('Lighthouse', ['1x1', '1x2']);
        $this->movie('Hidden Orchard', $this->bobs);
        $this->describe($birch['id'], ['added_at' => '2027-01-01 00:00:00+00']);
        $this->watchAs($this->ana);

        // Nothing in progress: the newest addition is featured and can be played.
        $home = $this->page('/');
        $this->assertStringNotContainsString('id="row-continue"', $home);
        $this->assertMatchesRegularExpression('/<h1 id="featured"[^>]*>Birch<\/h1>/', $home);
        $this->assertStringContainsString('href="/play/' . $birch['file'] . '"', $home);
        $this->assertStringNotContainsString('Hidden Orchard', $home);

        $this->watch($amber['file'], 300_000);
        $this->watch($show['files']['1x1'], 590_000);

        $home = $this->page('/');
        $this->assertStringContainsString('id="row-continue"', $home);
        $this->assertStringContainsString('href="/play/' . $show['files']['1x2'] . '"', $home);
        $this->assertStringContainsString('href="/play/' . $amber['file'] . '"', $home);
        $this->assertStringContainsString(lang('Browse.minutesLeft', [5]), $home);
        $this->assertStringContainsString(lang('Browse.code', [1, 2]), $home);

        // Another account sees only its own.
        $this->watchAs($this->bob);
        $home = $this->page('/');
        $this->assertStringContainsString('Hidden Orchard', $home);

        foreach (['Amber', 'Birch', 'Lighthouse', 'id="row-continue"'] as $theirs) {
            $this->assertStringNotContainsString($theirs, $home);
        }
    }

    public function testAnEmptyHomeSaysSo(): void
    {
        $this->watchAs($this->bob);

        $this->assertStringContainsString(esc(lang('Browse.home.empty')), $this->page('/'));
    }

    public function testAMoviePagePlaysResumesAndShowsItsFacts(): void
    {
        $movie = $this->movie('Amber');
        $this->describe($movie['id'], ['overview' => 'A quiet evening.', 'rating' => 7.25, 'content_rating' => 'PG']);
        $this->genre($movie['id'], 'Drama');
        $this->actor($movie['id'], 'Ana Pop', 'The Keeper');
        $this->watchAs($this->ana);

        $page = $this->page("titles/{$movie['id']}");

        foreach (['href="/play/' . $movie['file'] . '"', 'A quiet evening.', 'Drama', 'Ana Pop', 'The Keeper', 'PG', '1080p', 'Amber.mp4'] as $part) {
            $this->assertStringContainsString($part, $page);
        }

        $this->assertStringContainsString(lang('Browse.play'), $page);
        $this->assertStringNotContainsString('/admin/titles', $page);

        $this->watch($movie['file'], 300_000);
        $page = $this->page("titles/{$movie['id']}");
        $this->assertStringContainsString(lang('Browse.resume'), $page);
        $this->assertStringContainsString(lang('Browse.minutesLeft', [5]), $page);

        $this->watch($movie['file'], 590_000);
        $this->assertStringContainsString(lang('Browse.again'), $this->page("titles/{$movie['id']}"));
    }

    public function testNothingPlaysFromADisabledLibraryAndOthersGetNoPage(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Lighthouse', ['1x1']);
        $this->watchAs($this->bob);
        $this->assertNotFound("titles/{$movie['id']}");

        foreach ([$show['id'], $show['seasons'][1], $show['episodes']['1x1']] as $id) {
            $this->assertNotFound("titles/{$id}");
        }

        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);
        $this->watchAs($this->admin);

        foreach ([$movie['id'], $show['id']] as $id) {
            $page = $this->page("titles/{$id}");
            $this->assertStringNotContainsString('/play/', $page);
            $this->assertStringContainsString(esc(lang('Browse.title.disabled')), $page);
        }
    }

    public function testAShowPageHasSeasonsEpisodesAndPlaysTheNextOne(): void
    {
        $show = $this->show('Lighthouse', ['1x1', '1x2', '2x1', '0x1']);
        $this->describe($show['episodes']['2x1'], ['name' => 'Second Spring']);
        $this->watchAs($this->ana);
        $address = "titles/{$show['id']}";

        // The latest season opens first; the specials come after the seasons.
        $page = $this->page($address);
        $this->assertStringContainsString(esc(lang('Browse.title.next.start', [lang('Browse.code', [1, 1])])), $page);
        $this->assertStringContainsString('Second Spring', $page);
        $this->assertSame([2, 1, 0], $this->seasonOrder($page));

        // In a season the newest episode is the first of the list.
        $page = $this->page("{$address}?season=1");
        $this->assertStringNotContainsString('Second Spring', $page);
        $this->assertLessThan(
            strpos($page, 'id="episode-' . $show['episodes']['1x1'] . '"'),
            strpos($page, 'id="episode-' . $show['episodes']['1x2'] . '"'),
        );

        $this->watch($show['files']['1x1'], 590_000);
        $this->watch($show['files']['1x2'], 590_000);

        // The next episode to watch is offered above the list.
        $page = $this->page($address);
        $this->assertStringContainsString(esc(lang('Browse.title.next.next', [lang('Browse.code', [2, 1])])), $page);
        $this->assertStringContainsString('Second Spring', $page);
        $this->assertStringContainsString('href="/play/' . $show['files']['2x1'] . '"', $page);
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [2, 3]), $page);

        $this->visit("titles/{$show['seasons'][2]}")->assertRedirectTo(site_url("{$address}?season=2#episodes"));
        $this->visit("titles/{$show['episodes']['2x1']}")
            ->assertRedirectTo(site_url("{$address}?season=2#episode-{$show['episodes']['2x1']}"));
    }

    /** @return list<int> the season numbers of the show page's tabs, in order */
    private function seasonOrder(string $page): array
    {
        preg_match_all('/\?season=(\d+)#episodes/', $page, $found);

        return array_map(intval(...), $found[1]);
    }

    public function testTheBrowsingPagesSpeakBothLanguages(): void
    {
        $flat = static function (array $texts, string $prefix = '') use (&$flat): array {
            $keys = [];

            foreach ($texts as $key => $value) {
                array_push($keys, ...(is_array($value) ? $flat($value, "{$prefix}{$key}.") : [$prefix . $key]));
            }

            return $keys;
        };
        $keys = static fn (string $locale): array => $flat(require ROOTPATH . "modules/Browse/Language/{$locale}/Browse.php");

        $this->assertSame($keys('en'), $keys('ro'));

        $movie = $this->movie('Amber');
        $this->db->table('profiles')->where('id', $this->profiles[(int) $this->ana->id]->id)->update(['locale' => 'ro']);
        $this->watchAs($this->ana);

        $this->assertStringContainsString('Redați', $this->page("titles/{$movie['id']}"));
        $this->assertStringContainsString('Surprindeți-mă', $this->page('movies'));
    }

    public function testAdministratorsFindTheReviewQueueAmongTheAdminPages(): void
    {
        $this->watchAs($this->admin);

        $this->assertStringContainsString('href="/admin/review"', $this->page('admin'));
    }
}
