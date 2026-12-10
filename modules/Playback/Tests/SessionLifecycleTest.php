<?php

declare(strict_types=1);

namespace Modules\Playback\Tests;

use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobContext;
use Modules\Playback\Config\Services;
use Modules\Playback\Config\Streams;
use Modules\Playback\Jobs\PrunePlaybackSessionsJob;
use Modules\Playback\Tests\Support\SessionTestCase;

/**
 * What ends a playback session besides its player, how many one account may have
 * and when its row goes.
 *
 * @internal
 */
final class SessionLifecycleTest extends SessionTestCase
{
    protected function tearDown(): void
    {
        // The settings service keeps what it read: an ended account stays ended in later tests.
        Services::resetSingle('settings');

        parent::tearDown();
    }

    public function testSigningOutEndsOnlyTheSessionsOfThatBrowser(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $television = $this->started($file);

        // Another device of the same account.
        $this->useAnotherBrowser();
        $this->watchAs($this->ana);
        $phone = $this->started($file);

        $this->api('POST', 'api/v1/auth/logout')->assertStatus(204);

        $this->assertNotNull($this->sessionRow($phone['id'])['revoked_at']);
        $this->assertRefused($phone['url']);
        $this->assertServed($television['url']);

        // The cookie says which browser; only its hash is kept.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $this->sessionRow($phone['id'])['web_session_hash']);
        $this->assertNotSame($this->sessionRow($phone['id'])['web_session_hash'], $this->sessionRow($television['id'])['web_session_hash']);
    }

    public function testABrowserThatNeverPlayedSignsOutWithoutStoppingTheOthers(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));

        $this->useAnotherBrowser();
        $this->actingAs($this->ana);
        $this->api('POST', 'api/v1/auth/logout')->assertStatus(204);

        $this->assertServed($session['url']);
    }

    public function testEndingAllSessionsOfTheAccountRefusesEveryDevice(): void
    {
        $this->watchAs($this->ana);
        $session = $this->started($this->mediaFile('a.mp4'));
        $this->assertServed($session['url']);

        $this->session = [];
        service('signIn')->revokeSessions((int) $this->ana->id);

        $this->assertRefused($session['url']);
    }

    public function testOneAccountCannotTakeEveryStreamSlot(): void
    {
        config(Streams::class)->maxStreamsPerAccount = 1;
        $remux = $this->mediaFile('a.mkv');
        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, true, []);
        $this->watchAs($this->ana);
        $this->started($remux);

        // The server has two slots and this account may use one.
        $this->assertProblem($this->play($remux), 422, 'stream_limit_reached');
        $this->watchAs($this->bob);
        $this->started($remux);
    }

    public function testTheLimitPerAccountCanBeRaised(): void
    {
        config(Streams::class)->maxStreamsPerAccount = 2;
        $remux = $this->mediaFile('a.mkv');
        $this->watchAs($this->ana);
        $this->started($remux);
        $this->started($remux);

        $this->assertSame(2, (new Streams())->perAccount(1));
        $this->assertSame(3, (new Streams())->perAccount(4));
    }

    public function testSessionsThatEndedDaysAgoAreDeletedByAScheduledJob(): void
    {
        $file = $this->mediaFile('a.mp4');
        $this->watchAs($this->ana);
        $revoked = $this->started($file);
        $this->api('DELETE', 'api/v1/playback/' . $revoked['id'])->assertStatus(204);
        $idle = $this->started($file);

        $this->travel(2 * 86400);
        $this->prune();
        $this->assertSame(2, $this->db->table('playback_sessions')->countAllResults(), 'Recent ones stay.');

        $this->travel(2 * 86400);
        $this->watchAs($this->ana);
        $fresh = $this->started($file);
        $this->prune();

        $left = array_column($this->db->table('playback_sessions')->select('id')->get()->getResultArray(), 'id');
        $this->assertSame([$fresh['id']], $left);
        $this->assertNotContains($idle['id'], $left);

        $jobs = config(Jobs::class);
        $this->assertSame(PrunePlaybackSessionsJob::class, $jobs->handlers[PrunePlaybackSessionsJob::TYPE]);
        $this->assertSame(PrunePlaybackSessionsJob::TYPE, $jobs->schedule['prune-playback-sessions']['type']);
    }

    public function testTheSupervisorQueryUsesItsPartialIndex(): void
    {
        $query = $this->db->table('playback_sessions')->where('mode !=', 'direct')->where('status !=', 'stopped')->orderBy('created_at')->getCompiledSelect();
        $plan  = array_column($this->db->query('EXPLAIN QUERY PLAN ' . $query)->getResultArray(), 'detail');

        $this->assertStringContainsString('playback_sessions_streams', implode("\n", $plan));
    }

    private function prune(): void
    {
        $queue = service('jobQueue');
        $queue->push(PrunePlaybackSessionsJob::TYPE);
        $job = $queue->reserve();
        (new PrunePlaybackSessionsJob())->handle([], new JobContext($queue, $job, 60, static fn (): bool => false));
        $queue->complete($job);
        Services::resetSingle('grants');
    }
}
