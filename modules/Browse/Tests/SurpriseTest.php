<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;

/**
 * "Surprise me" opens only an unwatched title of the current filters, of this
 * profile (BRW-07).
 *
 * @internal
 */
final class SurpriseTest extends BrowseTestCase
{
    public function testOnlyAnUnwatchedTitleOfTheFiltersIsOpened(): void
    {
        $watched = $this->movie('Amber');
        $started = $this->movie('Birch');
        $new     = $this->movie('Cedar');
        $drama   = $this->genre($watched['id'], 'Drama');
        $this->genre($new['id'], 'Drama');
        $other = $this->movie('Dahlia');
        $gone  = $this->movie('Elm');
        $this->genre($gone['id'], 'Drama');
        $this->db->table('media_files')->where('id', $gone['file'])->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00+00']);
        $this->genre($this->movie('Hidden Orchard', $this->bobs)['id'], 'Drama');
        $this->watchAs($this->ana);
        $this->watch($watched['file'], 590_000);
        $this->watch($started['file'], 200_000);

        for ($i = 0; $i < 8; $i++) {
            // Not watched, not started, not missing, not another account's.
            $this->assertSurprises("movies?surprise=1&genre={$drama}", [$new['id']]);
            $this->assertSurprises('movies?surprise=1', [$new['id'], $other['id']]);
        }

        $this->assertSurprises('movies?surprise=1&q=dahl', [$other['id']]);
        $this->assertSurprises('movies?surprise=1&state=unwatched&q=cedar', [$new['id']]);
    }

    public function testItIsPerProfile(): void
    {
        $movie  = $this->movie('Amber');
        $second = $this->createProfile($this->ana, 'Second')->id;
        $this->watchAs($this->ana);
        $this->watch($movie['file'], 590_000);

        $this->assertNoSurprise('movies?surprise=1');
        $this->select($this->ana, $second);
        $this->assertSurprises('movies?surprise=1', [$movie['id']]);
    }

    public function testWithNothingToOfferTheListSaysSo(): void
    {
        $this->movie('Amber');
        $this->watchAs($this->ana);

        $this->assertNoSurprise('movies?surprise=1&state=watched');
        $this->assertNoSurprise('movies?surprise=1&q=zzzzzz');
        $this->assertNoSurprise("movies?surprise=1&library={$this->bobs->id}");

        // Nothing plays from a disabled library, even for who still sees it.
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);
        $this->watchAs($this->admin);
        $this->assertNoSurprise('movies?surprise=1');
    }

    public function testShowsAreSurprisesWhileNoEpisodeWasStarted(): void
    {
        $started = $this->show('Going', ['1x1', '1x2']);
        $new     = $this->show('New', ['1x1']);
        $this->watchAs($this->ana);
        $this->watch($started['files']['1x1'], 590_000);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSurprises('shows?surprise=1', [$new['id']]);
        }
    }

    /**
     * @param list<int> $any
     */
    private function assertSurprises(string $path, array $any): void
    {
        [$path, $query] = explode('?', $path, 2);
        parse_str($query, $params);
        $response = $this->send('GET', $path, $params);
        $target   = (string) $response->getRedirectUrl();

        $this->assertContains($target, array_map(static fn (int $id): string => site_url("titles/{$id}"), $any));
    }

    private function assertNoSurprise(string $path): void
    {
        $this->assertStringContainsString(esc(lang('Browse.list.noSurprise')), $this->results($path));
    }
}
