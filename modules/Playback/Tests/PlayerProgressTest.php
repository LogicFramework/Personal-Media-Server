<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What connects the player to watch data (TASKS T6.5): where its page resumes,
 * what it is told about the file, and the last report that ends a session.
 *
 * @internal
 */
final class PlayerProgressTest extends ActivityTestCase
{
    public function testThePageResumesWhereTheProfileStopped(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $this->assertSame(['0', (string) $movie['id'], ''], $this->player($movie['file']));

        $this->watch($movie['file'], 59_000);
        $this->assertSame('0', $this->player($movie['file'])[0]);

        $this->watch($movie['file'], 200_000);
        $this->assertSame('200000', $this->player($movie['file'])[0]);

        // A watched title starts over.
        $this->watch($movie['file'], 590_000);
        $this->assertSame('0', $this->player($movie['file'])[0]);
    }

    public function testEveryProfileResumesAtItsOwnPosition(): void
    {
        $movie = $this->movie('Aspen');
        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, true, []);
        $kid = $this->createProfile($this->ana, 'Kid');

        $this->watchAs($this->ana);
        $this->watch($movie['file'], 200_000);

        $this->api('POST', "api/v1/profiles/{$kid->id}/select", [])->assertStatus(200);
        $this->assertSame('0', $this->player($movie['file'])[0]);
        $this->watch($movie['file'], 300_000);
        $this->assertSame('300000', $this->player($movie['file'])[0]);

        $this->watchAs($this->bob);
        $this->assertSame('0', $this->player($movie['file'])[0]);

        $this->watchAs($this->ana);
        $this->assertSame('200000', $this->player($movie['file'])[0]);
    }

    public function testAPositionCarriesOverToAnotherVersionButNotToAnotherPart(): void
    {
        $movie = $this->movie('Aspen');
        $other = $this->mediaFile('Aspen 720p.mp4');
        $this->titles()->linkFile($other, [$movie['id']], 1, '720p');
        $this->watchAs($this->ana);
        $this->watch($movie['file'], 200_000);
        $this->assertSame('200000', $this->player($other)[0]);

        $long   = $this->movie('Birch');
        $second = $this->mediaFile('Birch cd2.mp4');
        $this->titles()->linkFile($second, [$long['id']], 2, null);
        $this->watch($long['file'], 200_000);
        $this->assertSame(['200000', (string) $long['id'], (string) $second], $this->player($long['file']));
        $this->assertSame(['0', (string) $long['id'], ''], $this->player($second));

        // The end of the first part leaves the title at the start of the second.
        $this->report($this->token($long['file']), self::DURATION, 'ended');
        $this->assertSame('0', $this->player($second)[0]);
        $this->watch($second, 100_000);
        $this->assertSame('100000', $this->player($second)[0]);
        $this->assertSame('0', $this->player($long['file'])[0]);
    }

    public function testTheNextPartIsNotOfferedWhileItsFileIsMissing(): void
    {
        $movie  = $this->movie('Aspen');
        $second = $this->mediaFile('Aspen cd2.mp4');
        $this->titles()->linkFile($second, [$movie['id']], 2, null);
        $this->db->table('media_files')->where('id', $second)->update(['status' => 'missing', 'missing_since' => '2026-12-02 10:00:00+00']);
        $this->watchAs($this->ana);

        $this->assertSame('', $this->player($movie['file'])[2]);
    }

    public function testAFileOfTwoEpisodesResumesAndLeadsPastBoth(): void
    {
        $show = $this->show('Ember', ['1x1+1x2', '1x3']);
        $this->watchAs($this->ana);
        $this->watch($show['files']['1x1'], 200_000);

        [$start, $title] = $this->player($show['files']['1x1']);
        $this->assertSame('200000', $start);
        $next = $this->read("titles/{$title}/next?media_file_id={$show['files']['1x1']}");
        $this->assertSame($show['episodes']['1x3'], $next['data']['title']['id']);
        $this->assertTrue($next['autoplay']);
    }

    public function testAFileOutsideTheCatalogHasNothingToResume(): void
    {
        $file = $this->mediaFile('loose.mp4');
        $this->watchAs($this->ana);

        $this->assertSame(['0', '', ''], $this->player($file));
    }

    public function testTheLastReportStoresThePositionAndEndsTheSession(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session = $this->started($movie['file']);
        $token   = explode('/', $session['url'])[2];

        $this->playerRequest($token, '{"position_ms":250000,"state":"paused","release":true}')->assertStatus(204);

        $this->assertSame('250000', $this->player($movie['file'])[0]);
        $this->assertNotNull($this->sessionRow($session['id'])['revoked_at']);
        $this->assertRefused($session['url']);
        $this->playerRequest($token, '{"position_ms":300000,"state":"playing"}')->assertStatus(404);
        $this->assertProblem($this->api('DELETE', 'api/v1/playback/' . $session['id']), 404, 'not_found');
        $this->assertSame('250000', $this->player($movie['file'])[0]);
        $this->seeInDatabase('audit_events', ['event' => 'playback.revoked', 'user_id' => $this->ana->id]);
    }

    public function testAnEndedReportMayEndTheSessionToo(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);

        $this->playerRequest($token, '{"position_ms":600000,"state":"ended","release":true}')->assertStatus(204);

        $this->assertSame('watched', $this->read("titles/{$movie['id']}/state")['state']);
        $this->playerRequest($token, '{"position_ms":600000,"state":"ended"}')->assertStatus(404);
    }

    public function testAReportWithoutReleaseKeepsTheSession(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);

        $this->playerRequest($token, '{"position_ms":250000,"state":"paused","release":false}')->assertStatus(204);
        $this->report($token, 260_000);
    }

    /** @return iterable<string, array{string}> */
    public static function badReleases(): iterable
    {
        yield 'a word' => ['{"position_ms":250000,"state":"paused","release":"yes"}'];

        yield 'a number' => ['{"position_ms":250000,"state":"paused","release":1}'];

        yield 'no position' => ['{"state":"paused","release":true}'];
    }

    #[DataProvider('badReleases')]
    public function testARefusedReportEndsNothing(string $body): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);

        $this->playerRequest($token, $body)->assertStatus(422);

        $this->assertSame([], $this->progressRows());
        $this->report($token, 250_000);
    }

    public function testTheLastReportBelongsToTheProfileOfItsSession(): void
    {
        $movie = $this->movie('Aspen');
        $kid   = $this->createProfile($this->ana, 'Kid');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);
        $this->api('POST', "api/v1/profiles/{$kid->id}/select", [])->assertStatus(200);

        $this->playerRequest($token, '{"position_ms":250000,"state":"paused","release":true}')->assertStatus(204);

        $this->assertSame('0', $this->player($movie['file'])[0]);
        $this->assertSame([$this->profiles[(int) $this->ana->id]->id], array_map(intval(...), array_column($this->progressRows(), 'profile_id')));
    }

    public function testThePageCarriesTheWordsOfTheOffer(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $body = (string) $this->visit('play/' . $movie['file'])->response()->getBody();

        foreach (['data-next-play', 'data-next-cancel', 'nextEpisode', 'nextPart', 'nextIn', 'stillWatching', 'episodeCode'] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }

        foreach (['en', 'ro'] as $locale) {
            $strings = (require dirname(__DIR__) . "/Language/{$locale}/Playback.php")['player'];

            foreach (['playNow', 'cancel', 'nextEpisode', 'nextPart', 'nextIn', 'stillWatching', 'episodeCode'] as $key) {
                $this->assertArrayHasKey($key, $strings, $locale);
            }
        }
    }

    /** @return array{string, string, string} start position, title and next part on the player page */
    private function player(int $fileId): array
    {
        $response = $this->visit('play/' . $fileId);
        $response->assertStatus(200);
        $body = (string) $response->response()->getBody();
        $this->assertSame(1, preg_match('/data-start-ms="(\d*)"\s+data-title="(\d*)" data-next-part="(\d*)"/', $body, $found));

        return [$found[1], $found[2], $found[3]];
    }
}
