<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use CodeIgniter\Test\TestResponse;
use Config\Encryption;
use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;

/**
 * Libraries, the lists of movies and shows and their filter choices, as an app
 * reads them: what the web pages show, within the libraries the account sees.
 *
 * @internal
 */
final class TitleListApiTest extends ApiTestCase
{
    public function testListGivesTheTitlesOfTheWebListInItsOrder(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $cedar = $this->movie('Cedar');
        $this->movie('Interstellar');
        $this->describe($amber['id'], ['year' => 1999, 'added_at' => '2026-03-01 00:00:00+00']);
        $this->describe($birch['id'], ['year' => 2020, 'added_at' => '2026-01-01 00:00:00+00']);
        $this->describe($cedar['id'], ['year' => 2015, 'added_at' => '2026-02-01 00:00:00+00']);
        $drama = $this->genre($birch['id'], 'Drama');
        $this->db->table('media_streams')->where('media_file_id', $cedar['file'])->where('kind', 'audio')->update(['language' => 'ro']);
        $token = $this->device($this->ana);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 590_000);
        $this->watch($birch['file'], 200_000);

        foreach (
            [
                'sort=year',
                'sort=added&reverse=1',
                "genre={$drama}",
                'year=2015',
                'state=unwatched',
                'q=Intersteller',
                'audio_lang=ro',
            ] as $query
        ) {
            $web = $this->names($this->results("movies?{$query}"));

            $this->assertNotSame([], $web, $query);
            $this->assertSame($web, $this->listed($token, "kind=movie&{$query}"), $query);
        }
    }

    public function testCardsCarryTheProfilesState(): void
    {
        $amber = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1', '1x2']);
        $token = $this->device($this->ana);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        $this->watch($show['files']['1x1'], 590_000);

        $this->assertSame([
            'id'                 => $amber['id'],
            'kind'               => 'movie',
            'name'               => 'Amber',
            'year'               => 2001,
            'poster'             => null,
            'state'              => 'partial',
            'percent'            => 33,
            'position_ms'        => 200_000,
            'duration_ms'        => null,
            'remaining_episodes' => null,
            'resolution'         => null,
            'media_file_id'      => null,
            'season_number'      => null,
            'episode_number'     => null,
            'show_id'            => null,
        ], $this->read200($token, 'titles?kind=movie')['data'][0]);

        $card = $this->read200($token, 'titles?kind=show')['data'][0];
        $this->assertSame(
            [$show['id'], 'show', 'partial', 0, 1, null],
            [$card['id'], $card['kind'], $card['state'], $card['position_ms'], $card['remaining_episodes'], $card['show_id']],
        );
    }

    public function testContinueCardsSayWhereAndWhatGoesOn(): void
    {
        $amber = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1', '1x2']);
        $this->watchAs($this->ana);
        $this->watch($amber['file'], 200_000);
        $this->watch($show['files']['1x1'], 590_000);

        $account = (int) $this->ana->id;
        $cards   = array_map(
            static fn ($card): array => service('apiPresenter')->card($card, $account),
            service('homeContent')->continueRow(new Actor($account, false), $this->profiles[$account]->id),
        );

        $this->assertSame(
            [
                [$show['episodes']['1x2'], 'episode', 0, 600_000, 1, 2, $show['id'], $show['files']['1x2']],
                [$amber['id'], 'movie', 200_000, 600_000, null, null, null, $amber['file']],
            ],
            array_map(static fn (array $c): array => [
                $c['id'], $c['kind'], $c['position_ms'], $c['duration_ms'],
                $c['season_number'], $c['episode_number'], $c['show_id'], $c['media_file_id'],
            ], $cards),
        );
    }

    public function testAReferenceNamesAnEpisodeWithItsShow(): void
    {
        $show = $this->show('Going', ['1x2']);
        $this->describe($show['id'], ['release_date' => '2011-04-17']);

        $episode = $this->titles()->find($show['episodes']['1x2']);
        $top     = $this->titles()->find($show['id']);

        $this->assertSame([
            'id'             => $show['episodes']['1x2'],
            'kind'           => 'episode',
            'name'           => '',
            'year'           => null,
            'season_number'  => 1,
            'episode_number' => 2,
            'show'           => ['id' => $show['id'], 'name' => 'Going', 'year' => 2011],
        ], service('apiPresenter')->ref($episode, $top));
        $this->assertSame(TitleKind::Show, $top->kind);
        $this->assertNull(service('apiPresenter')->ref($top, null)['show']);
    }

    public function testPagesAndMeta(): void
    {
        $this->movie('Amber');
        $this->movie('Birch');
        $this->movie('Cedar');
        $token = $this->device($this->ana);

        $first = $this->read200($token, 'titles?kind=movie&per_page=2');
        $this->assertSame(['Amber', 'Birch'], array_column($first['data'], 'name'));
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 3], $first['meta']);
        $this->assertSame(['Cedar'], $this->listed($token, 'kind=movie&per_page=2&page=2'));

        // Past the end there is nothing, never the last page again.
        foreach (['3', '999999999'] as $page) {
            $past = $this->read200($token, "titles?kind=movie&per_page=2&page={$page}");
            $this->assertSame([], $past['data']);
            $this->assertSame(['page' => (int) $page, 'per_page' => 2, 'total' => 3], $past['meta']);
        }

        $this->assertSame(['page' => 1, 'per_page' => 200, 'total' => 3], $this->read200($token, 'titles?kind=movie&per_page=999')['meta']);
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 3], $this->read200($token, 'titles?kind=movie')['meta']);

        $libraries = $this->read200($token, 'libraries?page=2');
        $this->assertSame([], $libraries['data']);
        $this->assertSame(['page' => 2, 'per_page' => 50, 'total' => 1], $libraries['meta']);
    }

    public function testHiddenLibrariesNeverShow(): void
    {
        $amber = $this->movie('Amber');
        $dune  = $this->movie('Dune', $this->bobs);
        $drama = $this->genre($amber['id'], 'Drama');
        $this->genre($dune['id'], 'Western');
        $this->describe($dune['id'], ['year' => 1965]);
        $token = $this->device($this->ana);

        $this->assertSame(['Amber'], $this->listed($token, 'kind=movie'));
        $this->assertSame([], $this->listed($token, "kind=movie&library={$this->bobs->id}"));
        $this->assertSame(
            ['data' => [['id' => $drama, 'name' => 'Drama']], 'meta' => ['page' => 1, 'per_page' => 1, 'total' => 1]],
            $this->read200($token, 'genres?kind=movie'),
        );
        $this->assertSame(
            ['data' => [2001], 'meta' => ['page' => 1, 'per_page' => 1, 'total' => 1]],
            $this->read200($token, 'years?kind=movie'),
        );
        $this->assertSame(
            [['id' => $this->films->id, 'name' => $this->films->name, 'kind' => 'movies', 'enabled' => true]],
            $this->read200($token, 'libraries')['data'],
        );
    }

    public function testYearsAreNewestFirst(): void
    {
        $this->describe($this->movie('Amber')['id'], ['year' => 1999]);
        $this->describe($this->movie('Birch')['id'], ['year' => 2020]);
        $token = $this->device($this->ana);

        $this->assertSame([2020, 1999], $this->read200($token, 'years?kind=movie')['data']);
        $this->assertSame([], $this->read200($token, 'years?kind=show')['data']);
        $this->assertSame([], $this->read200($token, 'genres?kind=show')['data']);
    }

    public function testKindIsRequired(): void
    {
        $token = $this->device($this->ana);

        foreach (['titles', 'genres', 'years'] as $path) {
            foreach (['', '?kind=', '?kind=season', '?kind=episode', '?kind[]=movie'] as $query) {
                $response = $this->bearer($token, 'GET', "api/v1/{$path}{$query}");

                $this->assertProblem($response, 422, 'validation_failed');
                $this->assertSame(['kind' => lang('Browse.error.kind')], $this->json($response)['errors'], $path . $query);
            }
        }
    }

    public function testOddParametersAreIgnored(): void
    {
        $this->movie('Amber');
        $token = $this->device($this->ana);
        $huge  = str_repeat('9', 30);

        foreach (['q[]=a', 'page=-1', 'year=abc', 'sort=x', 'page[]=2&per_page[]=1', "page={$huge}&per_page={$huge}&library={$huge}&genre={$huge}"] as $query) {
            $this->assertSame(['Amber'], $this->listed($token, "kind=movie&{$query}"), $query);
        }
    }

    public function testPosterIsASignedAddress(): void
    {
        $amber = $this->movie('Amber');
        $this->picture($amber['id'], 'poster');
        $token = $this->device($this->ana);

        $poster = $this->read200($token, 'titles?kind=movie')['data'][0]['poster'];
        $this->assertStringStartsWith('/artwork/pmsa_', $poster);
        $this->anonymous('GET', ltrim($poster, '/'))->assertStatus(200);

        config(Encryption::class)->key = '';
        $this->assertNull($this->read200($token, 'titles?kind=movie')['data'][0]['poster']);
    }

    public function testRefusals(): void
    {
        $this->movie('Amber');
        $unselected = service('devices')->create($this->ana, 'Television', 'webos', false, '10.0.0.7')->token;

        foreach (['libraries', 'titles?kind=movie', 'genres?kind=movie', 'years?kind=movie'] as $path) {
            $this->assertProblem($this->anonymous('GET', "api/v1/{$path}"), 401, 'unauthenticated');
            $this->assertProblem($this->bearer($unselected, 'GET', "api/v1/{$path}"), 403, 'profile_required');
        }

        $this->watchAs($this->ana);
        $this->assertSame(['Amber'], array_column($this->read('titles?kind=movie')['data'], 'name'));
    }

    public function testResponsesMatchTheDescription(): void
    {
        $amber = $this->movie('Amber');
        $this->genre($amber['id'], 'Drama');
        $token = $this->device($this->ana);

        $this->assertDocumented($this->read200($token, 'titles?kind=movie')['data'][0], 'Card');
        $this->assertDocumented($this->read200($token, 'libraries')['data'][0], 'Library');
        $this->assertDocumented($this->read200($token, 'genres?kind=movie')['data'][0], 'Genre');
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        $response = $this->bearer($token, 'GET', 'api/v1/' . $path);
        $response->assertStatus(200);

        return $this->json($response);
    }

    /** @return list<string> */
    private function listed(string $token, string $query): array
    {
        return array_column($this->read200($token, 'titles?' . $query)['data'], 'name');
    }
}
