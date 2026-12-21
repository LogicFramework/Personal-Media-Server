<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\ApiTestCase;
use Modules\Catalog\Services\TitleKind;

/**
 * One title and what it holds, as an app reads them: what the web pages show,
 * for the profile of the device.
 *
 * @internal
 */
final class TitleDetailApiTest extends ApiTestCase
{
    public function testMovieDetails(): void
    {
        $amber = $this->movie('Amber');
        $birch = $this->movie('Birch');
        $this->describe($amber['id'], [
            'original_name'  => 'Ambra',
            'release_date'   => '2001-03-04',
            'overview'       => 'A quiet evening.',
            'rating'         => 7.5,
            'content_rating' => 'PG',
            'rating_age'     => 10,
        ]);
        $drama      = $this->genre($amber['id'], 'Drama');
        $collection = $this->collection('Stones', [$amber['id'], $birch['id']]);
        $this->actor($amber['id'], 'Ana Pop', 'The Keeper');
        $person = (int) $this->db->table('people')->where('name', 'Ana Pop')->get()->getRow()->id;
        $this->db->table('title_extras')->insert([
            'title_id' => $amber['id'], 'tagline' => 'Stay a while.', 'status' => 'released', 'original_language' => 'ro', 'origin_country' => 'RO',
            'imdb_id' => 'tt0000001', 'trailer_key' => 'abcDEF12345', 'fetched_at' => '2026-12-01 00:00:00+00:00',
        ]);
        $this->picture($amber['id'], 'poster');
        $subtitle = $this->subtitle($amber['file'], ['relative_path' => 'Amber.en.srt', 'is_forced' => true]);
        $token    = $this->device($this->ana);
        $this->bearer($token, 'PUT', "api/v1/titles/{$amber['id']}/favorite")->assertStatus(204);

        $details = $this->read200($token, "titles/{$amber['id']}");
        $state   = $this->read200($token, "titles/{$amber['id']}/state");

        $this->assertStringStartsWith('/artwork/pmsa_', $details['poster']);
        unset($details['poster'], $state['title_id']);
        $this->assertSame($amber['file'], $state['media_file_id']);
        $this->assertSame([
            'id'             => $amber['id'],
            'kind'           => 'movie',
            'name'           => 'Amber',
            'original_name'  => 'Ambra',
            'year'           => 2001,
            'release_date'   => '2001-03-04',
            'overview'       => 'A quiet evening.',
            'tagline'        => 'Stay a while.',
            'rating'         => 7.5,
            'content_rating' => 'PG',
            'min_age'        => 10,
            'duration_ms'    => 600_000,
            'resolution'     => '1080p',
            'backdrop'       => null,
            'logo'           => null,
            'genres'         => [['id' => $drama, 'name' => 'Drama']],
            'cast'           => [['id' => $person, 'name' => 'Ana Pop', 'character' => 'The Keeper', 'photo' => null]],
            'directors'      => [],
            'status'            => 'released',
            'network'           => null,
            'next_air_date'     => null,
            'original_language' => 'ro',
            'origin_country'    => 'RO',
            'imdb_id'           => 'tt0000001',
            'trailer_url'       => 'https://www.youtube.com/watch?v=abcDEF12345',
            'collection'     => ['id' => $collection, 'name' => 'Stones'],
            'enabled'        => true,
            'state'          => $state,
            'favorite'       => true,
            'watchlist'      => false,
            'files'          => [[
                'id'          => $amber['file'],
                'name'        => 'Amber.mp4',
                'status'      => 'present',
                'duration_ms' => 600_000,
                'part'        => 1,
                'version'     => null,
                'video'       => ['codec' => 'h264', 'width' => 1920, 'height' => 1080, 'hdr_format' => null],
                'audio'       => [['index' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'en', 'label' => null, 'default' => true]],
                'subtitles'   => [['id' => $subtitle, 'language' => 'en', 'forced' => true, 'sdh' => false, 'format' => 'srt']],
            ]],
        ], $details);

        $this->bearer($token, 'PUT', "api/v1/titles/{$amber['id']}/watchlist")->assertStatus(204);
        $details = $this->read200($token, "titles/{$amber['id']}");
        $this->assertSame([true, true], [$details['favorite'], $details['watchlist']]);
        $this->assertSame(
            ['data' => [], 'meta' => ['page' => 1, 'per_page' => 50, 'total' => 0]],
            $this->read200($token, "titles/{$amber['id']}/children"),
        );
    }

    public function testShowSeasonEpisode(): void
    {
        $show = $this->show('Going', ['1x1', '1x2', '2x1', '0x1']);
        $this->describe($show['id'], ['release_date' => '2011-04-17']);
        $this->describe($show['episodes']['1x2'], ['name' => 'Second Spring', 'overview' => 'It goes on.', 'release_date' => '2011-04-24']);
        $this->picture($show['episodes']['1x2'], 'still');
        // A season and an episode of which no file is left.
        $empty = $this->titles()->season($show['id'], 3);
        $gone  = $this->titles()->episode($empty, 3, 1, '', '');
        $token = $this->device($this->ana);

        $details = $this->read200($token, "titles/{$show['id']}");
        $this->assertSame(['show', 'Going', 2011, true], [$details['kind'], $details['name'], $details['year'], $details['enabled']]);
        $this->assertSame(['state' => 'unwatched', 'episodes' => 3, 'watched' => 0, 'partial' => 0], $details['state']);
        $this->assertSame('start', $details['up_next']['kind']);
        $this->assertSame($show['episodes']['1x1'], $details['up_next']['title']['id']);
        $this->assertSame($show['files']['1x1'], $details['up_next']['media_file_id']);

        foreach (['duration_ms', 'resolution', 'collection', 'files'] as $absent) {
            $this->assertArrayNotHasKey($absent, $details);
        }

        $this->watchAs($this->ana);
        $this->watch($show['files']['1x1'], 590_000);

        $details = $this->read200($token, "titles/{$show['id']}");
        $this->assertSame(
            [
                'title' => [
                    'id'             => $show['episodes']['1x2'],
                    'kind'           => 'episode',
                    'name'           => 'Second Spring',
                    'year'           => 2011,
                    'season_number'  => 1,
                    'episode_number' => 2,
                    'show'           => ['id' => $show['id'], 'name' => 'Going', 'year' => 2011],
                ],
                'media_file_id' => $show['files']['1x2'],
                'position_ms'   => 0,
                'kind'          => 'next',
            ],
            $details['up_next'],
        );

        $this->watch($show['files']['1x2'], 200_000);

        $seasons = $this->read200($token, "titles/{$show['id']}/children");
        $this->assertSame([1, 2, 0], array_column($seasons['data'], 'season_number'));
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 3], $seasons['meta']);
        $this->assertSame(
            ['id' => $show['seasons'][1], 'kind' => 'season', 'season_number' => 1, 'state' => 'partial', 'episodes' => 2, 'watched' => 1, 'partial' => 1],
            $seasons['data'][0],
        );
        $this->assertSame([2], array_column($this->read200($token, "titles/{$show['id']}/children?per_page=1&page=2")['data'], 'season_number'));
        $this->assertSame([], $this->read200($token, "titles/{$show['id']}/children?page=9")['data']);

        $season = $this->read200($token, "titles/{$show['seasons'][1]}");
        $this->assertSame([
            'id'            => $show['seasons'][1],
            'kind'          => 'season',
            'season_number' => 1,
            'show'          => ['id' => $show['id'], 'name' => 'Going', 'year' => 2011],
            'enabled'       => true,
            'state'         => ['state' => 'partial', 'episodes' => 2, 'watched' => 1, 'partial' => 1],
        ], $season);

        $episodes = $this->read200($token, "titles/{$show['seasons'][1]}/children")['data'];
        $this->assertSame([1, 2], array_column($episodes, 'episode_number'));
        $this->assertSame(['watched', 'partial'], array_column($episodes, 'state'));
        $this->assertSame([0, 200_000], array_column($episodes, 'position_ms'));
        $this->assertSame([$show['files']['1x1'], $show['files']['1x2']], array_column($episodes, 'media_file_id'));
        $this->assertNull($episodes[0]['still']);
        $this->assertStringStartsWith('/artwork/pmsa_', $episodes[1]['still']);
        unset($episodes[1]['still']);
        $this->assertSame([
            'id'             => $show['episodes']['1x2'],
            'kind'           => 'episode',
            'name'           => 'Second Spring',
            'season_number'  => 1,
            'episode_number' => 2,
            'overview'       => 'It goes on.',
            'duration_ms'    => 600_000,
            'state'          => 'partial',
            'position_ms'    => 200_000,
            'media_file_id'  => $show['files']['1x2'],
        ], $episodes[1]);

        $episode = $this->read200($token, "titles/{$show['episodes']['1x2']}");
        $this->assertSame(
            [
                'id', 'kind', 'name', 'season_number', 'episode_number', 'show', 'overview', 'release_date',
                'duration_ms', 'still', 'enabled', 'state', 'files',
            ],
            array_keys($episode),
        );
        $this->assertSame(['2011-04-24', 600_000, true], [$episode['release_date'], $episode['duration_ms'], $episode['enabled']]);
        $this->assertSame(['partial', 200_000, $show['files']['1x2']], [$episode['state']['state'], $episode['state']['position_ms'], $episode['state']['media_file_id']]);
        $this->assertSame([$show['files']['1x2']], array_column($episode['files'], 'id'));
        $this->assertSame([], $this->read200($token, "titles/{$show['episodes']['1x2']}/children")['data']);

        // Without a file there is nothing to open.
        foreach ([$empty, $gone] as $id) {
            $this->assertHidden($token, (string) $id);
        }
    }

    public function testADisabledLibraryOffersNothingToPlay(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1', '1x2']);
        // The file says how long an episode is before the source does.
        $this->describe($show['episodes']['1x1'], ['runtime_ms' => 1_500_000]);
        // A member no longer sees a disabled library at all; an administrator still does.
        $token = $this->device($this->admin);
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);

        foreach ([$movie['id'], $show['id'], $show['seasons'][1], $show['episodes']['1x1']] as $id) {
            $this->assertFalse($this->read200($token, "titles/{$id}")['enabled']);
        }

        $this->assertNull($this->read200($token, "titles/{$movie['id']}")['state']['media_file_id']);
        $this->assertNull($this->read200($token, "titles/{$show['episodes']['1x1']}")['state']['media_file_id']);
        $this->assertNull($this->read200($token, "titles/{$show['id']}")['up_next']);
        $this->assertSame(
            [null, null],
            array_column($this->read200($token, "titles/{$show['seasons'][1]}/children")['data'], 'media_file_id'),
        );
        $this->assertSame(600_000, $this->read200($token, "titles/{$show['episodes']['1x1']}")['duration_ms']);
        $this->assertSame(600_000, $this->read200($token, "titles/{$show['seasons'][1]}/children")['data'][0]['duration_ms']);
    }

    public function testHiddenAndUnknownTitlesAre404(): void
    {
        $movie   = $this->movie('Dune', $this->bobs);
        $showId  = $this->titles()->insert($this->bobs->id, TitleKind::Show, 'theirs', 'Theirs', null);
        $season  = $this->titles()->season($showId, 1);
        $episode = $this->titles()->episode($season, 1, 1, '', '');
        $this->titles()->linkFile($this->mediaFile('Theirs.mp4', library: $this->bobs), [$episode], 1, null);
        $fileless = $this->titles()->insert($this->films->id, TitleKind::Movie, 'lost', 'Lost', 2001);
        $token    = $this->device($this->ana);

        foreach ([$movie['id'], $showId, $season, $episode, $fileless, 999999, str_repeat('9', 30)] as $id) {
            $this->assertHidden($token, (string) $id);
        }

        // They are there for their owner.
        $owner = $this->device($this->bob);

        foreach ([$movie['id'], $showId, $season, $episode] as $id) {
            $this->read200($owner, "titles/{$id}");
            $this->read200($owner, "titles/{$id}/children");
        }
    }

    public function testNoPathsAreExposed(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1']);
        $this->subtitle($movie['file'], ['relative_path' => 'subs/Amber.en.srt']);
        $token = $this->device($this->ana);
        $ids   = [$movie['id'], $show['id'], $show['seasons'][1], $show['episodes']['1x1']];

        foreach ($ids as $id) {
            foreach (["titles/{$id}", "titles/{$id}/children"] as $path) {
                $json = json_encode($this->read200($token, $path), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

                foreach ([$this->root, str_replace('\\', '/', $this->root), 'ana/films', 'subs/'] as $secret) {
                    $this->assertStringNotContainsString($secret, $json, $path);
                }
            }
        }
    }

    public function testResponsesMatchTheDescription(): void
    {
        $movie = $this->movie('Amber');
        $show  = $this->show('Going', ['1x1']);
        $token = $this->device($this->ana);

        foreach (
            [
                [$movie['id'], 'MovieDetails'],
                [$show['id'], 'ShowDetails'],
                [$show['seasons'][1], 'SeasonDetails'],
                [$show['episodes']['1x1'], 'EpisodeDetails'],
            ] as [$id, $schema]
        ) {
            $this->assertDocumented($this->read200($token, "titles/{$id}"), $schema);
        }

        $this->assertDocumented($this->read200($token, "titles/{$movie['id']}")['files'][0], 'File');
        $this->assertDocumented($this->read200($token, "titles/{$show['id']}/children")['data'][0], 'SeasonChild');
        $this->assertDocumented($this->read200($token, "titles/{$show['seasons'][1]}/children")['data'][0], 'EpisodeChild');
    }

    private function assertHidden(string $token, string $id): void
    {
        foreach (["api/v1/titles/{$id}", "api/v1/titles/{$id}/children"] as $path) {
            $this->assertProblem($this->bearer($token, 'GET', $path), 404, 'not_found');
        }
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        $response = $this->bearer($token, 'GET', 'api/v1/' . $path);
        $response->assertStatus(200);

        return $this->json($response);
    }
}
