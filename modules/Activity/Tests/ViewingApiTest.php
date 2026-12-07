<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Continue watching, next episode, manual marks and their isolation between
 * profiles (ACT-01, ACT-03 to ACT-06).
 *
 * @internal
 */
final class ViewingApiTest extends ActivityTestCase
{
    public function testContinueWatchingListsTheLatestActivityFirst(): void
    {
        $aspen = $this->movie('Aspen');
        $birch = $this->movie('Birch');
        $done  = $this->movie('Cedar');
        $show  = $this->show('Ember', ['1x1', '1x2', '2x1']);
        $this->watchAs($this->ana);

        $this->watch($aspen['file'], 100_000);
        $this->watch($show['files']['1x2'], 560_000);
        $this->watch($birch['file'], 200_000);
        $this->watch($done['file'], 600_000);

        $this->assertSame([
            [$birch['id'], 'resume', 200_000],
            [$show['episodes']['2x1'], 'next', 0],
            [$aspen['id'], 'resume', 100_000],
        ], $this->continueList());

        $list = $this->read('continue-watching?per_page=1&page=2');
        $this->assertSame(['page' => 2, 'per_page' => 1, 'total' => 3], $list['meta']);
        $entry = $list['data'][0];
        $this->assertSame(['id' => $show['id'], 'name' => 'Ember', 'year' => null], $entry['title']['show']);
        $this->assertSame(
            [2, 1, $show['files']['2x1'], self::DURATION],
            [$entry['title']['season_number'], $entry['title']['episode_number'], $entry['media_file_id'], $entry['duration_ms']],
        );

        // Resuming the first movie brings it to the front.
        $this->watch($aspen['file'], 300_000);
        $this->assertSame($aspen['id'], $this->continueList()[0][0]);
    }

    public function testTheLatestEntriesAreTheFirstOfTheWholeList(): void
    {
        $movies = [$this->movie('Aspen'), $this->movie('Birch'), $this->movie('Cedar')];
        $shows  = [$this->show('Ember', ['1x1', '1x2']), $this->show('Finch', ['1x1']), $this->show('Grove', ['1x1', '1x2'])];
        $this->watchAs($this->ana);
        $this->watch($movies[0]['file'], 100_000);
        $this->watch($shows[0]['files']['1x1'], 590_000);
        $this->watch($movies[1]['file'], 590_000);
        // A show watched to its end gives no entry, so more shows must be looked at.
        $this->watch($shows[1]['files']['1x1'], 590_000);
        $this->watch($shows[2]['files']['1x1'], 200_000);
        $this->watch($movies[2]['file'], 300_000);
        $this->watch($shows[0]['files']['1x2'], 100_000);

        $profile = $this->profiles[(int) $this->ana->id]->id;
        $actor   = $this->actorOf($this->ana);
        $whole   = service('viewing')->continueWatching($actor, $profile, 1, 50)['data'];
        $this->assertCount(4, $whole);

        foreach ([1, 2, 3, 4, 20] as $limit) {
            $this->assertSame(array_slice($whole, 0, $limit), service('viewing')->continueLatest($actor, $profile, $limit), "limit {$limit}");
        }
    }

    public function testTheNextEpisodeSkipsMissingOnesAndTheFileJustPlayed(): void
    {
        $show = $this->show('Ember', ['1x1+1x2', '1x3', '1x4', '0x1']);
        $this->db->table('media_files')->where('id', $show['files']['1x3'])
            ->update(['status' => 'missing', 'missing_since' => '2026-12-05 11:00:00+00']);
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $next = fn (string $code, string $query = ''): array => $this->read("titles/{$show['episodes'][$code]}/next{$query}");

        $offer = $next('1x1', '?media_file_id=' . $show['files']['1x1']);
        $this->assertTrue($offer['autoplay']);
        $this->assertSame($show['episodes']['1x4'], $offer['data']['title']['id']);
        $this->assertSame($show['files']['1x4'], $offer['data']['media_file_id']);
        // Without naming the file, the only one there is counts.
        $this->assertSame($show['episodes']['1x4'], $next('1x1')['data']['title']['id']);
        // Neither the last regular episode nor a special leads on.
        $this->assertNull($next('1x4')['data']);
        $this->assertNull($next('0x1')['data']);
        $this->assertNull($this->read("titles/{$movie['id']}/next")['data']);
        $this->assertProblem($this->api('GET', "api/v1/titles/{$movie['id']}/next?media_file_id=x"), 422, 'validation_failed');

        $this->db->table('profiles')->where('id', $this->profiles[(int) $this->ana->id]->id)->update(['autoplay_next' => false]);
        $this->assertFalse($next('1x1')['autoplay']);
    }

    public function testMarkingCascadesOverSeasonsAndShows(): void
    {
        $show = $this->show('Ember', ['1x1', '1x2', '2x1', '0x1']);
        $this->watchAs($this->ana);
        $state = function (int $id): array {
            $read = $this->read("titles/{$id}/state");

            return [$read['state'], $read['episodes'], $read['watched']];
        };

        $this->api('PUT', "api/v1/titles/{$show['seasons'][1]}/watched")->assertStatus(204);
        $this->assertSame(['watched', 2, 2], $state($show['seasons'][1]));
        $this->assertSame(['partial', 3, 2], $state($show['id']));
        $this->assertSame([[$show['episodes']['2x1'], 'next', 0]], $this->continueList());

        $this->api('PUT', "api/v1/titles/{$show['id']}/watched")->assertStatus(204);
        $this->assertSame(['watched', 3, 3], $state($show['id']));
        $this->assertCount(4, $this->progressRows());
        $this->assertSame([], $this->continueList());
        // A mark is not a viewing.
        $this->assertSame(0, $this->read('history')['meta']['total']);

        $this->api('DELETE', "api/v1/titles/{$show['episodes']['1x2']}/watched")->assertStatus(204);
        $this->assertSame('unwatched', $this->read("titles/{$show['episodes']['1x2']}/state")['state']);
        $this->api('DELETE', "api/v1/titles/{$show['id']}/watched")->assertStatus(204);
        $this->assertSame([], $this->progressRows());
    }

    public function testEveryProfileHasItsOwnActivity(): void
    {
        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, true, []);
        $movie = $this->movie('Aspen');
        $kid   = $this->createProfile($this->ana, 'Kid');
        $this->watchAs($this->ana);
        $this->watch($movie['file'], 100_000);

        $unseen = function () use ($movie): void {
            $this->assertSame('unwatched', $this->read("titles/{$movie['id']}/state")['state']);
            $this->assertSame([], $this->continueList());
            $this->assertSame([], $this->read('history')['data']);
            $this->api('DELETE', "api/v1/titles/{$movie['id']}/watched")->assertStatus(204);
        };

        // Another profile of the same account, then another account.
        $this->api('POST', "api/v1/profiles/{$kid->id}/select", [])->assertStatus(200);
        $unseen();
        $this->watchAs($this->bob);
        $unseen();
        $this->watch($movie['file'], 400_000);
        $this->api('PUT', "api/v1/titles/{$movie['id']}/watched")->assertStatus(204);

        $this->watchAs($this->ana);
        $this->assertSame([[$movie['id'], 'resume', 100_000]], $this->continueList());
        $this->assertSame(1, $this->read('history')['meta']['total']);

        // A profile takes its activity with it, and only its own.
        $this->db->table('profiles')->where('id', $this->profiles[(int) $this->bob->id]->id)->delete();
        $this->assertCount(1, $this->progressRows());
        $this->assertSame(1, $this->db->table('watch_history')->countAllResults());
    }

    public function testLosingAccessHidesActivityAndKeepsIt(): void
    {
        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, true, []);
        $movie = $this->movie('Aspen');
        $show  = $this->show('Ember', ['1x1', '1x2']);
        $this->watchAs($this->bob);
        $this->watch($movie['file'], 100_000);
        $this->watch($show['files']['1x1'], 560_000);
        $rows = $this->progressRows();

        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, false, []);

        $this->assertSame([], $this->continueList());
        $this->assertSame(0, $this->read('history')['meta']['total']);

        foreach ([$movie['id'], $show['id'], $show['episodes']['1x1'], 999_999] as $id) {
            $this->assertProblem($this->api('GET', "api/v1/titles/{$id}/state"), 404, 'not_found');
            $this->assertProblem($this->api('GET', "api/v1/titles/{$id}/next"), 404, 'not_found');
            $this->assertProblem($this->api('PUT', "api/v1/titles/{$id}/watched"), 404, 'not_found');
            $this->assertProblem($this->api('DELETE', "api/v1/titles/{$id}/watched"), 404, 'not_found');
        }

        $this->assertSame($rows, $this->progressRows());
    }

    public function testMissingFilesAndDisabledLibrariesKeepWatchData(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $this->watch($movie['file'], 100_000);
        $rows = $this->progressRows();

        $this->db->table('media_files')->where('id', $movie['file'])
            ->update(['status' => 'missing', 'missing_since' => '2026-12-05 11:00:00+00']);
        $this->assertSame([], $this->continueList());
        $state = $this->read("titles/{$movie['id']}/state");
        $this->assertSame(['partial', 100_000, null], [$state['state'], $state['position_ms'], $state['media_file_id']]);
        $this->assertSame(1, $this->read('history')['meta']['total']);

        $this->db->table('media_files')->where('id', $movie['file'])->update(['status' => 'present', 'missing_since' => null]);
        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => false]);
        $this->assertSame([], $this->continueList());

        $this->db->table('libraries')->where('id', $this->films->id)->update(['enabled' => true]);
        $this->assertSame([[$movie['id'], 'resume', 100_000]], $this->continueList());
        $this->assertSame($rows, $this->progressRows());

        // A purged entry takes no watch data with it.
        $this->db->table('media_files')->where('id', $movie['file'])->delete();
        $this->assertSame([null], array_column($this->progressRows(), 'media_file_id'));
        $this->assertSame(array_column($rows, 'position_ms'), array_column($this->progressRows(), 'position_ms'));
    }

    public function testActivityNeedsASignedInProfileAndACsrfToken(): void
    {
        $movie = $this->movie('Aspen');
        $paths = [
            ['GET', 'api/v1/continue-watching'],
            ['GET', 'api/v1/history'],
            ['GET', "api/v1/titles/{$movie['id']}/state"],
            ['GET', "api/v1/titles/{$movie['id']}/next"],
            ['PUT', "api/v1/titles/{$movie['id']}/watched"],
            ['DELETE', "api/v1/titles/{$movie['id']}/watched"],
        ];

        foreach ($paths as [$method, $path]) {
            $this->assertProblem($this->api($method, $path), 401, 'unauthenticated');
        }

        $this->createProfile($this->ana, 'Second');
        $this->actingAs($this->ana);

        foreach ($paths as [$method, $path]) {
            $this->assertProblem($this->api($method, $path), 403, 'profile_required');
        }

        $this->watchAs($this->ana);
        $this->assertProblem($this->send('PUT', "api/v1/titles/{$movie['id']}/watched"), 403, 'csrf_invalid');
        $this->assertSame([], $this->progressRows());
    }

    public function testThePlayerPageLinksTheEpisodesEitherSide(): void
    {
        // 1x3 is not on disk; 1x4 and 1x5 share a file.
        $show = $this->show('Ember', ['1x1', '1x2', '1x4+1x5', '2x1']);
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $page = fn (int $file): string => (string) $this->visit('play/' . $file)->response()->getBody();
        $link = static fn (int $file): string => 'href="/play/' . $file . '"';

        $middle = $page($show['files']['1x2']);
        $this->assertStringContainsString($link($show['files']['1x1']) . ' rel="prev"', $middle);
        $this->assertStringContainsString($link($show['files']['1x4']) . ' rel="next"', $middle);
        $this->assertStringContainsString(esc(lang('Playback.player.previousEpisode') . ': S1 · E1', 'attr'), $middle);

        $first = $page($show['files']['1x1']);
        $this->assertStringNotContainsString('rel="prev"', $first);
        $this->assertStringContainsString('rel="next"', $first);

        // The second half of a double file leads back past its own file and on to the next season.
        $double = $page($show['files']['1x5']);
        $this->assertStringContainsString($link($show['files']['1x2']) . ' rel="prev"', $double);
        $this->assertStringContainsString($link($show['files']['2x1']) . ' rel="next"', $double);

        $last = $page($show['files']['2x1']);
        $this->assertStringContainsString($link($show['files']['1x4']) . ' rel="prev"', $last);
        $this->assertStringNotContainsString('rel="next"', $last);

        // A movie has neither.
        $film = $page($movie['file']);
        $this->assertStringNotContainsString('rel="prev"', $film);
        $this->assertStringNotContainsString('rel="next"', $film);
    }
}
