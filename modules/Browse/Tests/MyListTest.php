<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use CodeIgniter\Security\Exceptions\SecurityException;
use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * Favorites, watchlist and marks by hand from the pages, and My List
 * (ACT-02, ACT-06): everything belongs to the selected profile.
 *
 * @internal
 */
final class MyListTest extends BrowseTestCase
{
    public function testWhatOneProfileListsAndMarksNoOtherSees(): void
    {
        $movie  = $this->movie('Amber');
        $show   = $this->show('Lighthouse', ['1x1']);
        $second = $this->createProfile($this->ana, 'Second')->id;
        $this->watchAs($this->ana);

        $this->submit("titles/{$movie['id']}/favorite", ['value' => '1'])
            ->assertRedirectTo(site_url("titles/{$movie['id']}#actions"));
        $this->submit("titles/{$show['id']}/watchlist", ['value' => '1']);
        $this->submit("titles/{$movie['id']}/watched", ['value' => '1']);

        $this->assertSame(['Amber'], $this->names($this->page('my-list?tab=favorites')));
        $this->assertSame(['Lighthouse'], $this->names($this->page('my-list')));
        $this->assertSame(['Amber'], $this->names($this->results('movies?state=watched')));
        // Watched and favorite are pressed, the watchlist button is not.
        $this->assertSame(2, substr_count($this->page("titles/{$movie['id']}"), 'aria-pressed="true"'));

        $this->select($this->ana, $second);
        $this->assertSame([], $this->names($this->page('my-list?tab=favorites')));
        $this->assertSame([], $this->names($this->page('my-list')));
        $this->assertSame([], $this->names($this->results('movies?state=watched')));
        $this->assertStringNotContainsString('aria-pressed="true"', $this->page("titles/{$movie['id']}"));

        // Taking it off the second profile's lists takes nothing from the first.
        $this->submit("titles/{$movie['id']}/favorite", ['value' => '0']);
        $this->watchAs($this->ana);
        $this->assertSame(['Amber'], $this->names($this->page('my-list?tab=favorites')));

        $this->submit("titles/{$movie['id']}/favorite", ['value' => '0', 'from' => 'favorites'])
            ->assertRedirectTo(site_url('my-list?tab=favorites'));
        $this->assertSame([], $this->names($this->page('my-list?tab=favorites')));
    }

    public function testASeasonAndAnEpisodeCanBeMarkedAndCleared(): void
    {
        $show = $this->show('Lighthouse', ['1x1', '1x2', '2x1']);
        $this->watchAs($this->ana);
        $address = "titles/{$show['id']}";

        $this->submit("titles/{$show['seasons'][1]}/watched", ['value' => '1'])
            ->assertRedirectTo(site_url("{$address}?season=1#episodes"));
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [2, 3]), $this->page($address));

        $episode = $show['episodes']['1x2'];
        $this->submit("titles/{$episode}/watched", ['value' => '0'])
            ->assertRedirectTo(site_url("{$address}?season=1#episode-{$episode}"));
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [1, 3]), $this->page($address));

        $this->submit("{$address}/watched", ['value' => '1']);
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [3, 3]), $this->page($address));
        $this->submit("{$address}/watched", ['value' => '0']);
        $this->assertStringContainsString(lang('Browse.title.watchedOf', [0, 3]), $this->page($address));
    }

    public function testNothingIsMarkedOnWhatTheAccountMayNotSee(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Lighthouse', ['1x1']);
        $this->watchAs($this->bob);

        foreach (['watched', 'favorite', 'watchlist'] as $action) {
            $this->assertSubmitNotFound("titles/{$movie['id']}/{$action}", ['value' => '1']);
            $this->assertSubmitNotFound("titles/{$show['episodes']['1x1']}/{$action}", ['value' => '1']);
        }

        $this->watchAs($this->ana);
        // Only movies and shows are listed, and a value is 1 or 0.
        $this->assertSubmitNotFound("titles/{$show['episodes']['1x1']}/favorite", ['value' => '1']);
        $this->assertSubmitNotFound("titles/{$movie['id']}/favorite", ['value' => 'yes']);
        $this->assertSubmitNotFound('titles/99999999999999999999/favorite', ['value' => '1']);

        foreach (['favorites', 'watchlist_items', 'playback_progress'] as $table) {
            $this->assertSame(0, $this->db->table($table)->countAllResults(), $table);
        }
    }

    public function testAButtonPressNeedsTheTokenAndLeadsNowhereElse(): void
    {
        $movie = $this->movie('Amber');
        $this->watchAs($this->ana);
        $this->submit("titles/{$movie['id']}/favorite", ['value' => '1', 'from' => 'https://elsewhere.example'])
            ->assertRedirectTo(site_url("titles/{$movie['id']}#actions"));

        try {
            $this->send('POST', "titles/{$movie['id']}/watchlist", ['value' => '1'])->assertStatus(403);
        } catch (SecurityException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $this->db->table('watchlist_items')->countAllResults());
    }

    public function testListsKeepButHideWhatCanNoLongerBeSeen(): void
    {
        $movie = $this->movie('Amber');
        $this->db->table('library_shares')->insert(['library_id' => $this->films->id, 'user_id' => $this->bob->id]);
        $this->watchAs($this->bob);
        $this->submit("titles/{$movie['id']}/watchlist", ['value' => '1']);
        $this->submit("titles/{$movie['id']}/watched", ['value' => '1']);
        $this->assertSame(['Amber'], $this->names($this->page('my-list')));

        $this->db->table('library_shares')->truncate();

        $this->assertSame([], $this->names($this->page('my-list')));
        $this->assertStringNotContainsString('Amber', $this->page('my-list?tab=history'));
        $this->assertSame(1, $this->db->table('watchlist_items')->countAllResults());
    }

    public function testHistoryListsTheViewingsOfTheProfile(): void
    {
        $show = $this->show('Lighthouse', ['1x1']);
        $this->watchAs($this->ana);
        $this->assertStringContainsString(esc(lang('Browse.mylist.empty.history')), $this->page('my-list?tab=history'));

        $this->watch($show['files']['1x1'], 590_000);

        $history = $this->page('my-list?tab=history');
        $this->assertStringContainsString('Lighthouse', $history);
        $this->assertStringContainsString(lang('Browse.code', [1, 1]), $history);
        $this->assertStringContainsString(lang('Browse.mylist.completed'), $history);
    }
}
