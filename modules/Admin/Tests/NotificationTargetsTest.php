<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Config\Services;
use Modules\Admin\Jobs\AnnounceJob;
use Modules\Admin\Jobs\DeliverNotificationJob;
use Modules\Admin\Services\NotificationSender;
use Modules\Admin\Services\NotificationTargets;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\JobContext;
use RuntimeException;

/**
 * Webhooks and ntfy (ADM-09): the targets, what is sent where, signing, and that delivery happens in
 * the worker with the queue's retries.
 *
 * @internal
 */
final class NotificationTargetsTest extends AdminTestCase
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    private array $sent = [];

    private int $answer = 200;

    protected function setUp(): void
    {
        parent::setUp();

        Services::injectMock('notificationSender', new NotificationSender(function (string $url, array $headers, string $body): int {
            if ($this->answer === 0) {
                throw new RuntimeException('connection refused to ' . $url);
            }

            $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body];

            return $this->answer;
        }));
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['notificationTargets', 'announcements', 'notifications', 'titleRequests'] as $name) {
            Services::resetSingle($name);
        }
    }

    /** @param list<string> $events */
    private function webhook(array $events = ['titles', 'requests', 'updates'], string $secret = 'a-shared-secret-of-the-receiver'): int
    {
        $this->assertSame([], service('notificationTargets')->add((int) $this->admin->id, ['kind' => 'webhook', 'url' => 'https://hooks.example.test/in/abc123', 'secret' => $secret, 'events' => $events]));
        service('announcements')->startCursor();

        return (int) $this->db->table('notification_targets')->selectMax('id')->get()->getRow()->id;
    }

    /** @param list<string> $events */
    private function ntfy(array $events = ['titles', 'requests', 'updates']): int
    {
        $this->assertSame([], service('notificationTargets')->add((int) $this->admin->id, ['kind' => 'ntfy', 'url' => 'https://ntfy.example.test', 'topic' => 'pms_news', 'token' => 'tk_secrettoken', 'events' => $events]));
        service('announcements')->startCursor();

        return (int) $this->db->table('notification_targets')->selectMax('id')->get()->getRow()->id;
    }

    /** @return list<array<string, mixed>> queued jobs of a type, oldest first */
    private function jobs(string $type): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'payload' => json_decode((string) $row['payload'], true)],
            $this->db->table('jobs')->where('type', $type)->where('status', 'queued')->orderBy('id')->get()->getResultArray(),
        );
    }

    /** Other work (the scans of new libraries) waits, so that reserve() takes a delivery. */
    private function onlyDeliveriesDue(): void
    {
        $this->db->table('jobs')->where('type !=', DeliverNotificationJob::TYPE)->where('status', 'queued')->update(['available_at' => '2999-01-01 00:00:00']);
    }

    /** Runs every queued delivery as the worker does, once each. */
    private function deliverAll(): void
    {
        $queue = service('jobQueue');
        $this->onlyDeliveriesDue();

        foreach ($this->jobs(DeliverNotificationJob::TYPE) as $row) {
            $this->db->table('jobs')->where('id', $row['id'])->update(['available_at' => '2000-01-01 00:00:00']);
            $job = $queue->reserve();
            $this->assertNotNull($job);
            (new DeliverNotificationJob())->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
            $queue->complete($job);
        }
    }

    public function testOnlyPlainHttpAddressesWithoutCredentialsAreAccepted(): void
    {
        foreach (['https://ntfy.sh', 'http://192.168.1.5:8080/hook?x=1', 'https://hooks.example.test/in/abc'] as $good) {
            $this->assertSame($good, NotificationTargets::validUrl($good), $good);
        }

        foreach (['', 'ftp://example.test/x', 'file:///etc/passwd', 'javascript:alert(1)', 'https://user:pass@example.test/', 'https://user@example.test/', 'https://example.test/#frag', 'https:///path', 'https://exa mple.test', "https://example.test/\n", 'https://' . str_repeat('a', 500) . '.test', '//example.test'] as $bad) {
            $this->assertNull(NotificationTargets::validUrl($bad), $bad);
        }
    }

    public function testATargetIsRefusedWithoutAUsableAddressTopicOrEvent(): void
    {
        $targets = service('notificationTargets');
        $admin   = (int) $this->admin->id;

        $this->assertNotSame([], $targets->add($admin, ['kind' => 'webhook', 'url' => 'ftp://x.test', 'events' => ['titles']]));
        $this->assertNotSame([], $targets->add($admin, ['kind' => 'ntfy', 'url' => 'https://ntfy.sh', 'topic' => 'no spaces', 'events' => ['titles']]));
        $this->assertNotSame([], $targets->add($admin, ['kind' => 'webhook', 'url' => 'https://x.test', 'events' => ['who_watched']]));
        $this->assertNotSame([], $targets->add($admin, ['kind' => 'email', 'url' => 'https://x.test', 'events' => ['titles']]));
        $this->assertNotSame([], $targets->add($admin, ['kind' => 'webhook', 'url' => 'https://x.test', 'secret' => "a\nb", 'events' => ['titles']]));
        $this->assertSame([], $targets->all());

        for ($i = 0; $i < NotificationTargets::MAX; $i++) {
            $this->assertSame([], $targets->add($admin, ['kind' => 'webhook', 'url' => 'https://x.test/' . $i, 'events' => ['titles']]));
        }

        $this->assertSame([lang('Admin.integrations.targets.errMany', [NotificationTargets::MAX])], $targets->add($admin, ['kind' => 'webhook', 'url' => 'https://x.test/11', 'events' => ['titles']]));
    }

    public function testAddressesTokensAndSecretsAreStoredSealedAndNeverAudited(): void
    {
        $this->ntfy();
        $this->webhook();

        $stored = json_encode($this->db->table('notification_targets')->get()->getResultArray(), JSON_THROW_ON_ERROR)
            . json_encode($this->db->table('audit_events')->get()->getResultArray(), JSON_THROW_ON_ERROR);

        foreach (['tk_secrettoken', 'pms_news', 'a-shared-secret-of-the-receiver', 'abc123'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }

        $this->assertSame(['ntfy.example.test', 'hooks.example.test'], array_column(service('notificationTargets')->all(), 'host'));
        $this->assertCount(2, $this->audited('integrations.target_added'));
        $this->assertSame('tk_secrettoken', service('notificationTargets')->find(1)['token']);
    }

    public function testAWebhookIsSignedWithItsSecret(): void
    {
        $target  = ['kind' => 'webhook', 'url' => 'https://hooks.example.test/in', 'topic' => '', 'token' => '', 'secret' => 'shh'];
        $request = NotificationSender::request($target, ['event' => 'test', 'title' => 'Ünïcode', 'text' => 'x', 'url' => '', 'items' => []]);

        $this->assertSame('sha256=' . hash_hmac('sha256', $request['body'], 'shh'), $request['headers']['X-PMS-Signature']);
        $this->assertSame('test', $request['headers']['X-PMS-Event']);
        $this->assertSame('Ünïcode', json_decode($request['body'], true)['title']);

        $unsigned = NotificationSender::request(['secret' => ''] + $target, ['event' => 'test']);
        $this->assertArrayNotHasKey('X-PMS-Signature', $unsigned['headers']);
    }

    public function testNtfyGetsItsJsonFormatAtTheServerRootWithTheToken(): void
    {
        $request = NotificationSender::request(
            ['kind' => 'ntfy', 'url' => 'https://ntfy.example.test/', 'topic' => 'news', 'token' => 'tk_1', 'secret' => ''],
            ['event' => 'titles', 'title' => 'New movies: 1', 'text' => 'Dune (2021)', 'url' => 'https://pms.test/titles/5'],
        );

        $this->assertSame('https://ntfy.example.test/', $request['url']);
        $this->assertSame('Bearer tk_1', $request['headers']['Authorization']);
        $this->assertSame(['topic' => 'news', 'title' => 'New movies: 1', 'message' => 'Dune (2021)', 'tags' => ['clapper'], 'click' => 'https://pms.test/titles/5'], json_decode($request['body'], true));
    }

    public function testAnswersDecideBetweenRetryGivingUpAndSuccess(): void
    {
        $id      = $this->webhook();
        $targets = service('notificationTargets');
        $target  = $targets->find($id);
        $sender  = service('notificationSender');

        $sender->send($target, ['event' => 'test']);
        $this->assertCount(1, $this->sent);

        foreach ([503 => RuntimeException::class, 429 => RuntimeException::class, 404 => PermanentJobFailure::class, 0 => RuntimeException::class] as $status => $class) {
            $this->answer = $status;

            try {
                $sender->send($target, ['event' => 'test']);
                $this->fail('No exception for ' . $status);
            } catch (RuntimeException $e) {
                $this->assertInstanceOf($class, $e);
                // Errors never carry the address, which may hold a secret.
                $this->assertStringNotContainsString('abc123', $e->getMessage());
                $this->assertSame($status === 0 ? 'unreachable' : 'HTTP ' . $status, $e->getMessage());
            }
        }
    }

    public function testAFailedDeliveryIsRetriedByTheQueueAndTheOutcomeShown(): void
    {
        $id = $this->webhook();
        service('announcements')->test($id);
        $this->answer = 503;
        $this->onlyDeliveriesDue();
        $queue        = service('jobQueue');
        $job          = $queue->reserve();

        try {
            (new DeliverNotificationJob())->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
            $this->fail('The delivery did not fail.');
        } catch (RuntimeException $e) {
            $queue->fail($job, $e->getMessage());
        }

        $row = $this->db->table('jobs')->where('id', $job->id)->get()->getRowArray();
        $this->assertSame('queued', $row['status']);
        $this->assertSame('HTTP 503', $row['error']);
        $this->assertSame(['failed', 'HTTP 503'], [service('notificationTargets')->all()[0]['last_status'], service('notificationTargets')->all()[0]['last_error']]);

        $this->answer = 204;
        $this->deliverAll();
        $this->assertSame('sent', service('notificationTargets')->all()[0]['last_status']);
    }

    public function testANewerVersionIsAnnouncedToTheTargetsThatWantIt(): void
    {
        $this->ntfy(['updates']);
        $this->webhook(['titles']);

        service('notifications')->recordUpdate('v9.9.9');

        // The page or job that recorded it only queued a run.
        $this->assertCount(1, $this->jobs(AnnounceJob::TYPE));
        $this->assertSame([], $this->sent);

        $this->assertSame(1, service('announcements')->run());
        $this->deliverAll();

        $this->assertCount(1, $this->sent);
        $this->assertSame('https://ntfy.example.test/', $this->sent[0]['url']);
        $this->assertStringContainsString('v9.9.9', json_decode($this->sent[0]['body'], true)['message']);

        // Run again: nothing new after the cursor.
        $this->assertSame(0, service('announcements')->run());
    }

    public function testATargetAddedLaterDoesNotGetWhatHappenedBefore(): void
    {
        service('notifications')->recordUpdate('v1.0.0');
        $this->assertSame([], $this->jobs(AnnounceJob::TYPE));

        $this->webhook();

        $this->assertSame(0, service('announcements')->run());
    }

    public function testARequestSaysWhatWasAskedForButNotWho(): void
    {
        $this->webhook(['requests']);
        $this->ntfy(['titles']);

        service('titleRequests')->add((int) $this->ana->id, 'Dune: Part Two');
        $this->deliverAll();

        $this->assertCount(1, $this->sent);
        $body = json_decode($this->sent[0]['body'], true);
        $this->assertSame('requests', $body['event']);
        $this->assertSame('Dune: Part Two', $body['text']);
        $this->assertStringEndsWith('/admin/requests', $body['url']);
        $this->assertStringNotContainsString('anamaria', $this->sent[0]['body']);
    }

    public function testNewTitlesBecomeOneMessageForTheMoviesAndOneForEachShow(): void
    {
        $messages = service('announcements')->messages([
            ['kind' => 'movie', 'title' => ['id' => 4, 'kind' => 'movie', 'name' => 'Dune', 'year' => 2021], 'episodes' => [], 'version' => null],
            ['kind' => 'episodes', 'title' => ['id' => 7, 'kind' => 'show', 'name' => 'Severance', 'year' => 2022], 'episodes' => [
                ['id' => 8, 'name' => 'Hello', 'season_number' => 2, 'episode_number' => 1],
                ['id' => 9, 'name' => 'Goodbye', 'season_number' => 2, 'episode_number' => 2],
            ], 'version' => null],
            ['kind' => 'movie', 'title' => ['id' => 5, 'kind' => 'movie', 'name' => 'Arrival', 'year' => null], 'episodes' => [], 'version' => null],
        ]);

        $this->assertCount(2, $messages);
        $this->assertSame('Dune (2021), Arrival', $messages[0]['text']);
        $this->assertSame(['movie', 'movie'], array_column($messages[0]['items'], 'kind'));
        $this->assertStringContainsString('S02E01, S02E02', $messages[1]['text']);
        $this->assertStringEndsWith('/titles/7', $messages[1]['url']);
        $this->assertSame([['season' => 2, 'episode' => 1, 'name' => 'Hello'], ['season' => 2, 'episode' => 2, 'name' => 'Goodbye']], $messages[1]['items'][0]['episodes']);
    }

    public function testTheAdministratorAddsTestsAndRemovesATargetWithThePassword(): void
    {
        $this->watchAs($this->admin);
        $fields = ['kind' => 'ntfy', 'url' => 'https://ntfy.example.test', 'topic' => 'pms_news', 'events' => ['titles']];

        $this->submit('admin/integrations/targets', $fields)->assertStatus(302);
        $this->assertSame(lang('Identity.error.confirmationRequired'), $this->flashed('error'));
        $this->assertSame([], service('notificationTargets')->all());

        $this->confirmed('admin/integrations/targets', $fields)->assertStatus(302);
        $this->assertCount(1, service('notificationTargets')->all());
        $id = service('notificationTargets')->all()[0]['id'];

        $page = $this->body('admin/integrations');
        $this->assertStringContainsString('ntfy.example.test', $page);
        $this->assertStringNotContainsString('pms_news', $page);

        // The test only queues a delivery; nothing leaves during the request.
        $this->submit("admin/integrations/targets/{$id}/test")->assertStatus(302);
        $this->assertCount(1, $this->jobs(DeliverNotificationJob::TYPE));
        $this->assertSame([], $this->sent);

        $this->confirmed("admin/integrations/targets/{$id}/delete")->assertStatus(302);
        $this->assertSame([], service('notificationTargets')->all());
        $this->assertCount(1, $this->audited('integrations.target_removed'));

        // A delivery queued for a removed target sends nothing.
        $this->deliverAll();
        $this->assertSame([], $this->sent);
    }

    public function testMembersCannotManageTargets(): void
    {
        $id = $this->webhook();
        $this->watchAs($this->ana);

        $this->confirmed('admin/integrations/targets', ['kind' => 'webhook', 'url' => 'https://evil.test', 'events' => ['titles']])->assertStatus(403);
        $this->submit("admin/integrations/targets/{$id}/test")->assertStatus(403);
        $this->confirmed("admin/integrations/targets/{$id}/delete")->assertStatus(403);

        $this->assertCount(1, service('notificationTargets')->all());
        $this->assertSame([], $this->jobs(DeliverNotificationJob::TYPE));
    }
}
