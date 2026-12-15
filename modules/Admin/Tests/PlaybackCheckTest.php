<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Admin\Config\Services;
use Config\Services as AppServices;
use Modules\Admin\Jobs\PlaybackCheckJob;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Jobs\Services\JobContext;

/**
 * The page that says why a file does not play, and the trial run it asks the worker for.
 *
 * @internal
 */
final class PlaybackCheckTest extends AdminTestCase
{
    protected function freshServices(): void
    {
        parent::freshServices();

        foreach (['playbackChecks', 'playbackDiagnosis'] as $name) {
            AppServices::resetSingle($name);
        }
    }

    public function testOnlyAnAdministratorMayLookOrAsk(): void
    {
        $file = $this->mediaFile('a.mkv');

        $this->watchAs($this->ana);

        $this->assertSame(403, $this->visit('admin/playback-check/' . $file)->response()->getStatusCode());
        $this->assertSame(403, $this->submit('admin/playback-check/' . $file)->response()->getStatusCode());
        $this->assertSame(0, $this->db->table('jobs')->where('type', PlaybackCheckJob::TYPE)->countAllResults());
    }

    public function testThePageShowsTheFileAndWhatWouldBeDoneForCast(): void
    {
        $file = $this->mediaFile('Show/a.mkv');

        $this->watchAs($this->admin);
        $page = $this->body('admin/playback-check/' . $file);

        $this->assertStringContainsString('a.mkv', $page);
        $this->assertStringContainsString('h264 High', $page);
        // Matroska is not a Cast container: the engine repackages it.
        $this->assertStringContainsString('container_unsupported', $page);
        $this->assertStringContainsString(lang('Admin.playbackCheck.devices.chromecast_google_tv'), $page);
        $this->assertStringNotContainsString('Admin.playbackCheck', $page);
    }

    public function testAnUnknownFileIsNotFound(): void
    {
        $this->watchAs($this->admin);

        $this->expectException(PageNotFoundException::class);

        $this->visit('admin/playback-check/99999');
    }

    public function testAskingQueuesOneRunAndIsRecorded(): void
    {
        $file = $this->mediaFile('a.mkv');
        $this->watchAs($this->admin);

        $this->submit('admin/playback-check/' . $file)->assertRedirectTo('/admin/playback-check/' . $file);
        $this->assertSame(lang('Admin.playbackCheck.queued'), $this->flashed('message'));

        $this->submit('admin/playback-check/' . $file);
        $this->assertSame(lang('Admin.playbackCheck.already'), $this->flashed('message'));

        $job = $this->db->table('jobs')->where('type', PlaybackCheckJob::TYPE)->get()->getResultArray();
        $this->assertCount(1, $job);
        $this->assertSame(['file' => $file], json_decode($job[0]['payload'], true));
        $this->assertCount(1, $this->audited('playback_check.requested'));
    }

    public function testTheWorkersResultIsShownOnThePage(): void
    {
        $file = $this->mediaFile('a.mkv');
        // The file's content is not media: the trial says so instead of crashing.
        $queue = service('jobQueue');
        $queue->push(PlaybackCheckJob::TYPE, ['file' => $file]);
        $job = $queue->reserve();
        (new PlaybackCheckJob())->handle($job->payload, new JobContext($queue, $job, 60, static fn (): bool => false));
        $queue->complete($job);

        $this->watchAs($this->admin);
        $page = $this->body('admin/playback-check/' . $file);

        $this->assertStringContainsString(lang('Playback.probe.reason.unreadable'), $page);
        $this->assertSame('unreadable', Services::playbackChecks()->latest($file)['reason'] ?? null);
    }
}
