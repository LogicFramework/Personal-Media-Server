<?php

declare(strict_types=1);

namespace Modules\Activity\Tests;

use Modules\Activity\Config\Activity;
use Modules\Activity\Tests\Support\ActivityTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reports of a player and what they leave behind (ACT-01, ACT-03).
 *
 * @internal
 */
final class ProgressApiTest extends ActivityTestCase
{
    protected function tearDown(): void
    {
        $config                     = config(Activity::class);
        $config->recordAfterSeconds = 60;
        $config->watchedPercent     = 90;

        parent::tearDown();
    }

    public function testThresholdsDecideWhatIsStored(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);
        $state = "titles/{$movie['id']}/state";

        $this->report($token, 59_999);
        $this->assertSame([], $this->progressRows());
        $this->assertSame('unwatched', $this->read($state)['state']);

        $this->report($token, 60_000);
        $partial = $this->read($state);
        $this->assertSame(['partial', 60_000, self::DURATION, $movie['file'], 0], [
            $partial['state'], $partial['position_ms'], $partial['duration_ms'], $partial['media_file_id'], $partial['play_count'],
        ]);

        // Starting over does not wipe the position until it counts again.
        $this->report($token, 1000);
        $this->assertSame(60_000, $this->read($state)['position_ms']);

        $this->report($token, 539_999);
        $this->assertSame('partial', $this->read($state)['state']);

        $this->report($token, 540_000);
        $this->report($token, 599_000, 'ended');
        $watched = $this->read($state);
        $this->assertSame(['watched', 0, 1], [$watched['state'], $watched['position_ms'], $watched['play_count']]);
    }

    public function testThresholdsAreConfigurable(): void
    {
        $config                     = config(Activity::class);
        $config->recordAfterSeconds = 5;
        $config->watchedPercent     = 50;
        $movie                      = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);

        $this->report($token, 5000);
        $this->assertSame('partial', $this->read("titles/{$movie['id']}/state")['state']);
        $this->report($token, 300_000);
        $this->assertSame('watched', $this->read("titles/{$movie['id']}/state")['state']);
    }

    public function testAFileWithTwoEpisodesCountsForBoth(): void
    {
        $show = $this->show('Ember', ['1x1+1x2', '1x3']);
        $this->watchAs($this->ana);

        $this->watch($show['files']['1x1'], 560_000);

        $this->assertSame(['watched', 'watched'], array_column($this->progressRows(), 'state'));
        $this->assertSame([[$show['episodes']['1x3'], 'next', 0]], $this->continueList());
    }

    public function testTheEndOfAPartLeadsToTheNextPart(): void
    {
        $movie  = $this->movie('Long');
        $second = $this->mediaFile('Long cd2.mp4');
        $this->titles()->linkFile($second, [$movie['id']], 2, null);
        $this->watchAs($this->ana);
        $state = "titles/{$movie['id']}/state";

        $this->watch($movie['file'], 590_000);
        $after = $this->read($state);
        $this->assertSame(['partial', 0, $second], [$after['state'], $after['position_ms'], $after['media_file_id']]);

        $this->watch($second, 590_000);
        $this->assertSame('watched', $this->read($state)['state']);
    }

    public function testReportsOfOneViewingMakeOneHistoryEntry(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $token = $this->token($movie['file']);

        $this->report($token, 100_000);
        $this->travel(600);
        $this->report($token, 560_000);
        $this->report($token, 590_000, 'ended');

        $history = $this->read('history');
        $this->assertSame(1, $history['meta']['total']);
        $this->assertSame(['2026-12-05T12:00:00Z', '2026-12-05T12:10:00Z', true, 'browser'], [
            $history['data'][0]['started_at'],
            $history['data'][0]['ended_at'],
            $history['data'][0]['completed'],
            $history['data'][0]['target'],
        ]);

        // Watching again right away, and again after a break.
        $this->travel(60);
        $this->report($token, 100_000);
        $this->travel(1801);
        $this->report($token, 200_000);

        $history = $this->read('history?per_page=2');
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 3], $history['meta']);
        $this->assertSame([false, false], array_column($history['data'], 'completed'));
        $this->assertSame([true], array_column($this->read('history?per_page=2&page=2')['data'], 'completed'));
    }

    public function testAPausedPlayerDoesNotKeepTheGrantInUse(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session = $this->started($movie['file']);
        $token   = explode('/', $session['url'])[2];
        $seen    = fn (): string => $this->sessionRow($session['id'])['last_seen_at'];
        $before  = $seen();

        $this->travel(120);
        $this->report($token, 100_000, 'paused');
        $this->assertSame($before, $seen());
        $this->assertCount(1, $this->progressRows());

        $this->report($token, 100_000);
        $this->assertNotSame($before, $seen());
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidReportsStoreNothing(string $body): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);

        $response = $this->playerRequest($this->token($movie['file']), $body);

        $this->assertProblem($response, 422, 'validation_failed');
        $response->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame([], $this->progressRows());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['position'];
        yield 'negative' => ['{"position_ms":-1,"state":"playing"}'];
        yield 'text' => ['{"position_ms":"90000","state":"playing"}'];
        yield 'fraction' => ['{"position_ms":90000.5,"state":"playing"}'];
        yield 'unknown state' => ['{"position_ms":90000,"state":"stopped"}'];
        yield 'no state' => ['{"position_ms":90000}'];
    }

    public function testOnlyALiveGrantReports(): void
    {
        $movie = $this->movie('Aspen');
        $this->watchAs($this->ana);
        $session = $this->started($movie['file']);
        $token   = explode('/', $session['url'])[2];
        $body    = '{"position_ms":90000,"state":"playing"}';

        $this->playerRequest('pmsg_' . str_repeat('A', 43), $body)->assertStatus(404);
        $this->api('DELETE', 'api/v1/playback/' . $session['id'])->assertStatus(204);
        $this->playerRequest($token, $body)->assertStatus(404);
        $this->assertSame([], $this->progressRows());
    }

    public function testACastReceiverMayAskFirst(): void
    {
        $response = $this->send('OPTIONS', 'stream/anything/progress');

        $response->assertStatus(204);
        $response->assertHeader('Access-Control-Allow-Methods', 'POST, OPTIONS');
        $response->assertHeader('Access-Control-Allow-Headers', 'Content-Type');
    }

    public function testAFileOutsideTheCatalogRecordsNothing(): void
    {
        $file = $this->mediaFile('loose.mp4');
        $this->watchAs($this->ana);

        $this->watch($file, 90_000);

        $this->assertSame([], $this->progressRows());
    }
}
