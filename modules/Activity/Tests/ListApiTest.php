<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Favorites and watchlist through the API (ACT-02): isolated per profile and
 * limited to what the account may see.
 *
 * @internal
 */
final class ListApiTest extends ActivityTestCase
{
    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('profileLists');
    }

    public function testEveryProfileKeepsItsOwnLists(): void
    {
        $movie  = $this->movie('Amber');
        $show   = $this->show('Lighthouse', ['1x1']);
        $second = $this->createProfile($this->ana, 'Second')->id;
        $this->watchAs($this->ana);

        $this->api('PUT', "api/v1/titles/{$movie['id']}/favorite")->assertStatus(204);
        // Adding twice and removing what is not there change nothing.
        $this->api('PUT', "api/v1/titles/{$movie['id']}/favorite")->assertStatus(204);
        $this->api('DELETE', "api/v1/titles/{$movie['id']}/watchlist")->assertStatus(204);
        $this->travel(60);
        $this->api('PUT', "api/v1/titles/{$show['id']}/favorite")->assertStatus(204);
        $this->api('PUT', "api/v1/titles/{$show['id']}/watchlist")->assertStatus(204);

        $this->assertSame([$show['id'], $movie['id']], $this->listed('favorites'));
        $this->assertSame([$show['id']], $this->listed('watchlist'));

        $this->actingAs($this->ana);
        $this->api('POST', "api/v1/profiles/{$second}/select", [])->assertStatus(200);
        $this->assertSame([], $this->listed('favorites'));
        $this->assertSame([], $this->listed('watchlist'));
        $this->api('DELETE', "api/v1/titles/{$movie['id']}/favorite")->assertStatus(204);

        $this->watchAs($this->ana);
        $this->assertSame([$show['id'], $movie['id']], $this->listed('favorites'));
        $this->api('DELETE', "api/v1/titles/{$show['id']}/favorite")->assertStatus(204);
        $this->assertSame([$movie['id']], $this->listed('favorites'));
        $this->assertSame([$show['id']], $this->listed('watchlist'));
    }

    public function testOnlyVisibleMoviesAndShowsAreListed(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Lighthouse', ['1x1']);
        $this->watchAs($this->bob);

        $this->api('PUT', "api/v1/titles/{$movie['id']}/favorite")->assertStatus(404);
        $this->api('PUT', 'api/v1/titles/999999/watchlist')->assertStatus(404);

        $this->watchAs($this->ana);

        foreach ([$show['seasons'][1], $show['episodes']['1x1']] as $id) {
            $this->api('PUT', "api/v1/titles/{$id}/watchlist")->assertStatus(422);
        }

        $this->db->table('library_shares')->insert(['library_id' => $this->films->id, 'user_id' => $this->bob->id]);
        $this->watchAs($this->bob);
        $this->api('PUT', "api/v1/titles/{$movie['id']}/watchlist")->assertStatus(204);
        $this->assertSame([$movie['id']], $this->listed('watchlist'));

        $this->db->table('library_shares')->truncate();
        $this->assertSame([], $this->listed('watchlist'));
        $this->assertSame(1, $this->db->table('watchlist_items')->countAllResults());
    }

    public function testListsNeedASignedInProfileAndACsrfToken(): void
    {
        $movie = $this->movie('Amber');

        $this->api('GET', 'api/v1/favorites')->assertStatus(401);
        $this->watchAs($this->ana);
        $this->headers = ['Content-Type' => 'application/json'];
        $this->send('PUT', "api/v1/titles/{$movie['id']}/favorite")->assertStatus(403);
        $this->assertSame(0, $this->db->table('favorites')->countAllResults());
    }

    /** @return list<int> */
    private function listed(string $list): array
    {
        return array_map(static fn (array $entry): int => $entry['title']['id'], $this->read($list)['data']);
    }
}
