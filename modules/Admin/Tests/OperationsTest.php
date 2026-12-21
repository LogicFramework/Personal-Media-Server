<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Config\App;
use Config\Pms;
use Config\Services as AppServices;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Checks\TranscodeCheck;
use Modules\Admin\Health\Doctor;
use Modules\Admin\Health\Status;
use Modules\Admin\Health\Text;
use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Admin\Tests\Support\FakeCheck;
use Modules\Jobs\Services\JobStatus;
use Modules\Jobs\Services\Worker;
use Modules\Library\Process\ProcessResult;
use Modules\Library\Tests\Support\FakeProcessRunner;
use Modules\Playback\Config\Services as Playback;
use Modules\Playback\Services\Hls\FfmpegCommand;
use Modules\Playback\Services\Sessions\PlaybackLimits;
use Modules\Playback\Services\Decision\TranscodeSettings;
use Modules\Playback\Services\Hls\VideoEncoder;

/**
 * Jobs, streams, settings and health (ADM-01, ADM-03 to ADM-05).
 *
 * @internal
 */
final class OperationsTest extends AdminTestCase
{
    public function testListsRetriesAndCancelsJobs(): void
    {
        $queue  = service('jobQueue');
        $failed = $queue->push('broken_work', ['library_id' => 7], maxAttempts: 1)->id;
        $queue->fail($queue->reserve(), 'It <broke> badly.');
        $waiting = $queue->push('later_work', delaySeconds: 3600)->id;
        $this->watchAs($this->admin);

        $page = $this->body('admin/jobs');
        $this->assertStringContainsString('broken_work', $page);
        $this->assertStringContainsString('It &lt;broke&gt; badly.', $page);
        // The payload is put into words; a type without a name keeps its own.
        $detail = lang('Admin.jobs.detail.deletedLibrary', ['7']);
        $this->assertStringContainsString($detail, $page);
        $this->assertStringNotContainsString('library_id', $page);
        // The filter narrows the list; the panel above it still names recent work.
        $this->assertStringNotContainsString($detail, $this->body('admin/jobs?status=queued'));

        $this->submit("admin/jobs/{$failed}/retry");
        $this->submit("admin/jobs/{$waiting}/cancel");

        $this->assertSame(JobStatus::Queued, service('jobQueue')->find($failed)->status);
        $this->assertSame(JobStatus::Cancelled, service('jobQueue')->find($waiting)->status);
        $this->assertCount(1, $this->audited('job.retried'));
        $this->assertCount(1, $this->audited('job.cancelled'));

        $this->submit("admin/jobs/{$failed}/retry");
        $this->assertSame(lang('Admin.jobs.notRetried'), $this->flashed('error'));
        $this->assertCount(1, $this->audited('job.retried'));
    }

    public function testFailedJobsAreRetriedOrDeletedTogether(): void
    {
        $queue = service('jobQueue');
        $fail  = static function (string $type, ?string $key = null, string $line = 'default') use ($queue): int {
            $id = $queue->push($type, queue: $line, maxAttempts: 1, dedupeKey: $key)->id;
            $queue->fail($queue->reserve([$line]), 'The worker stopped responding.');

            return $id;
        };
        $plain = $fail('broken_work');
        $older = $fail('refresh', 'refresh:1');
        $newer = $fail('refresh', 'refresh:1');
        $this->watchAs($this->admin);

        $page = $this->body('admin/jobs?status=failed');
        $this->assertStringContainsString(lang('Admin.jobs.retryAll', [3]), $page);
        $this->assertStringContainsString('action="/admin/jobs/failed/delete"', $page);
        $this->assertStringNotContainsString('action="/admin/jobs/failed/retry"', $this->body('admin/jobs'));

        // Of two failed jobs doing the same work only the newest waits in the queue.
        $this->submit('admin/jobs/failed/retry');
        $this->assertSame(JobStatus::Queued, $queue->find($plain)->status);
        $this->assertSame(JobStatus::Queued, $queue->find($newer)->status);
        $this->assertSame(JobStatus::Failed, $queue->find($older)->status);
        $this->assertSame(lang('Admin.jobs.allRetried', [2]) . ' ' . lang('Admin.jobs.someLeft', [1]), $this->flashed('message'));
        $this->assertSame(['count' => 2], json_decode($this->audited('jobs.failed_retried')[0]['context'], true));

        $this->submit('admin/jobs/failed/retry');
        $this->assertSame(lang('Admin.jobs.noneRetried'), $this->flashed('error'));

        // The newest job of a schedule entry stays: the scheduler reads its last run from it.
        $scheduled = $fail('nightly', 'schedule:nightly', 'other');
        $this->submit('admin/jobs/failed/delete');
        $this->assertNull($queue->find($older));
        $this->assertNotNull($queue->find($scheduled));
        $this->assertNotNull($queue->find($plain));
        $this->assertSame(lang('Admin.jobs.allDeleted', [1]), $this->flashed('message'));
        $this->assertCount(1, $this->audited('jobs.failed_deleted'));
    }

    public function testShowsScanResults(): void
    {
        $this->db->table('scan_runs')->insert(['library_id' => $this->films->id, 'kind' => 'full', 'status' => 'failed', 'files_seen' => 41, 'message' => 'The disk went away.']);
        $this->watchAs($this->admin);

        $page = $this->body('admin/jobs');

        $this->assertStringContainsString('Films of anamaria', $page);
        $this->assertStringContainsString('The disk went away.', $page);
    }

    public function testAnUnknownJobIsNotFound(): void
    {
        $this->watchAs($this->admin);

        $this->expectException(PageNotFoundException::class);
        $this->submit('admin/jobs/999999/cancel');
    }

    public function testListsAndStopsStreams(): void
    {
        $file = $this->mediaFile('film.mp4');
        $this->watchAs($this->ana);
        $playback = $this->started($file);
        $this->watchAs($this->admin);

        $page = $this->body('admin/streams');
        $this->assertStringContainsString('anamaria', $page);
        $this->assertStringContainsString('main:ana/films/film.mp4', $page);
        // The grant token is nowhere on the page.
        $this->assertStringNotContainsString('pmsg_', $page);

        $this->submit("admin/streams/{$playback['id']}/stop");

        $this->assertSame(lang('Admin.streams.stopped'), $this->flashed('message'));
        $this->assertRefused($playback['url']);
        $this->assertStringContainsString(lang('Admin.streams.none'), $this->body('admin/streams'));
        $this->assertSame('administrator', json_decode($this->audited('playback.revoked')[0]['context'], true)['reason']);

        $this->submit("admin/streams/{$playback['id']}/stop");
        $this->assertSame(lang('Admin.streams.gone'), $this->flashed('error'));
    }

    public function testSavesAndRestoresPlaybackLimits(): void
    {
        $this->watchAs($this->admin);
        $defaults = PlaybackLimits::current();

        $this->confirmed('admin/settings', $this->settings(['maxStreams' => '5', 'cacheLimitBytes' => '30', 'cacheHardLimitBytes' => '40']));

        $this->assertSame(lang('Admin.settings.saved'), $this->flashed('message'));
        $this->freshServices();
        $saved = PlaybackLimits::current();
        $this->assertSame(5, $saved->maxStreams);
        $this->assertSame(30 * 1_073_741_824, $saved->cacheLimitBytes);
        $this->assertSame($defaults->streamIdleSeconds, $saved->streamIdleSeconds);
        // The server configuration itself is not touched.
        $this->assertSame($defaults->maxStreams, config(Pms::class)->maxStreams);
        $this->assertSame(
            ['maxStreams' => 5, 'cacheLimitBytes' => 30, 'cacheHardLimitBytes' => 40],
            json_decode($this->audited('settings.changed')[0]['context'], true),
        );

        $this->submit('admin/settings/reset');
        $this->freshServices();
        $this->assertEquals($defaults, PlaybackLimits::current());
        $this->assertCount(1, $this->audited('settings.reset'));
    }

    public function testASavedStreamLimitAppliesToPlayback(): void
    {
        $first  = $this->mediaFile('one.mkv');
        $second = $this->mediaFile('two.mkv');
        $this->watchAs($this->admin);
        $this->confirmed('admin/settings', $this->settings(['maxStreams' => '1']));

        $this->watchAs($this->ana);
        $this->started($first);

        $this->assertProblem($this->play($second), 422, 'stream_limit_reached');
    }

    public function testRefusesSettingsOutsideTheirRangeAndSavesNothing(): void
    {
        $this->watchAs($this->admin);
        $defaults = PlaybackLimits::current();

        foreach (
            [
            ['maxStreams' => '0'],
            ['maxStreams' => '3', 'streamIdleSeconds' => 'soon'],
            ['cacheLimitBytes' => '50', 'cacheHardLimitBytes' => '40'],
            ['grantIdleSeconds' => '48', 'grantLifetimeSeconds' => '24'],
            ] as $wrong
        ) {
            $this->confirmed('admin/settings', $this->settings($wrong));
            $this->assertNotSame('', $this->flashed('error'));
            $this->freshServices();
            $this->assertEquals($defaults, PlaybackLimits::current());
        }

        $this->assertSame([], $this->audited('settings.changed'));
    }

    public function testCastingIsSwitchedOnWithThePasswordAndOffEndsCasts(): void
    {
        $file = $this->mediaFile('film.mp4');
        config(App::class)->baseURL = 'https://pms.example.com/';
        $this->watchAs($this->admin);

        $this->assertStringNotContainsString('name="castEnabled" value="1" aria-describedby="cast-help" checked', $this->body('admin/settings'));
        $this->submit('admin/settings/cast', ['castEnabled' => '1', 'castDevice' => 'google_tv_streamer', 'password' => 'not the password']);
        $this->assertFalse(Playback::castSupport()->enabled());

        $this->confirmed('admin/settings/cast', ['castEnabled' => '1', 'castDevice' => 'google_tv_streamer']);
        $this->freshServices();
        $this->assertTrue(Playback::castSupport()->enabled());
        $this->assertSame('google_tv_streamer', Playback::castSupport()->device()->value);
        $this->assertSame(
            ['castEnabled' => true, 'castDevice' => 'google_tv_streamer'],
            json_decode($this->audited('settings.changed')[0]['context'], true),
        );

        $this->watchAs($this->ana);
        $cast    = $this->started($file, ['target' => 'cast']);
        $browser = $this->started($file);
        $this->assertServed($cast['url']);

        $this->watchAs($this->admin);
        $this->confirmed('admin/settings/cast', ['castDevice' => 'google_tv_streamer']);
        $this->freshServices();

        $this->assertFalse(Playback::castSupport()->enabled());
        $this->assertRefused($cast['url']);
        $this->assertServed($browser['url']);
    }

    public function testRefusesAnUnknownCastDevice(): void
    {
        $this->watchAs($this->admin);
        $this->confirmed('admin/settings/cast', ['castEnabled' => '1', 'castDevice' => 'toaster']);
        $this->assertSame(lang('Admin.settings.cast.unknownDevice'), $this->flashed('error'));
        $this->assertFalse(Playback::castSupport()->enabled());
    }

    public function testVideoConversionIsSwitchedOnWithThePasswordAndOffEndsConversions(): void
    {
        $file = $this->mediaFile('film.mp4', [$this->video('mpeg4', 'Simple'), $this->audio(1)]);
        $this->watchAs($this->admin);
        $page = $this->body('admin/settings');
        $this->assertStringContainsString(esc(lang('Admin.settings.transcode.warning')), $page);
        $this->assertFalse(TranscodeSettings::current()->enabled);

        $form = ['videoTranscodeEnabled' => '1', 'videoTranscodeMaxHeight' => '720', 'videoEncoder' => 'vaapi'];
        $this->submit('admin/settings/transcoding', $form + ['password' => 'not the password']);
        $this->assertFalse(TranscodeSettings::current()->enabled);

        $this->confirmed('admin/settings/transcoding', $form);
        $this->freshServices();
        $this->assertEquals(new TranscodeSettings(true, 720, VideoEncoder::Vaapi), TranscodeSettings::current());
        $this->assertSame(
            ['videoTranscodeEnabled' => true, 'videoTranscodeMaxHeight' => 720, 'videoEncoder' => 'vaapi'],
            json_decode($this->audited('settings.changed')[0]['context'], true),
        );

        $this->watchAs($this->ana);
        $converted = $this->started($file);
        $this->assertSame('video_transcode', $converted['mode']);

        $this->watchAs($this->admin);
        $this->confirmed('admin/settings/transcoding', ['videoTranscodeMaxHeight' => '720', 'videoEncoder' => 'vaapi']);
        $this->freshServices();

        $this->assertFalse(TranscodeSettings::current()->enabled);
        $this->assertNotNull($this->sessionRow($converted['id'])['revoked_at']);
        $this->assertRefused($converted['url']);
    }

    public function testRefusesUnknownConversionChoicesAndResetForgetsThem(): void
    {
        $this->watchAs($this->admin);

        foreach ([['2160', 'software'], ['720', 'magic']] as [$height, $encoder]) {
            $this->confirmed('admin/settings/transcoding', ['videoTranscodeEnabled' => '1', 'videoTranscodeMaxHeight' => $height, 'videoEncoder' => $encoder]);
            $this->assertSame(lang('Admin.settings.transcode.unknownChoice'), $this->flashed('error'));
            $this->assertFalse(TranscodeSettings::current()->enabled);
        }

        $this->confirmed('admin/settings/transcoding', ['videoTranscodeEnabled' => '1', 'videoTranscodeMaxHeight' => '720', 'videoEncoder' => 'nvenc']);
        $this->confirmed('admin/settings/reset');
        $this->freshServices();

        $this->assertEquals(new TranscodeSettings(), TranscodeSettings::current());
    }

    public function testTheTranscodeCheckTriesTheEncodersWhenConversionIsOn(): void
    {
        $processes = FakeProcessRunner::returning(new ProcessResult(0, '', ''));
        $command   = new FfmpegCommand('ffmpeg', 0, 0);
        $off       = (new TranscodeCheck($processes, $command, static fn () => new TranscodeSettings()))->run();

        $this->assertSame([Status::Skipped], array_column($off, 'status'));
        $this->assertSame([], $processes->calls);

        $on = (new TranscodeCheck($processes, $command, static fn () => new TranscodeSettings(true, encoder: VideoEncoder::Vaapi)))->run();
        $this->assertSame([Status::Ok, Status::Ok], array_column($on, 'status'));
        $this->assertCount(2, $processes->calls);

        $failing = FakeProcessRunner::returning(new ProcessResult(1, '', 'no device'));
        $broken  = (new TranscodeCheck($failing, $command, static fn () => new TranscodeSettings(true, encoder: VideoEncoder::Nvenc)))->run();
        $this->assertSame([Status::Failed, Status::Warning], array_column($broken, 'status'));
    }

    public function testTheHealthPageRunsNoProgramAndAsksTheWorker(): void
    {
        $processes = FakeProcessRunner::returning(new ProcessResult(0, '', ''));
        AppServices::injectMock('processRunner', $processes);
        $this->watchAs($this->admin);

        $this->assertStringContainsString(lang('Admin.health.never'), $this->body('admin/health'));
        $this->submit('admin/health');
        $this->assertSame(lang('Admin.health.queued'), $this->flashed('message'));
        $this->submit('admin/health');
        $this->assertSame(lang('Admin.health.already'), $this->flashed('message'));
        $this->assertStringContainsString(lang('Admin.health.waiting'), $this->body('admin/health'));

        $this->assertSame(1, $this->db->table('jobs')->where('type', HealthCheckJob::TYPE)->countAllResults());
        $this->assertCount(1, $this->audited('health.requested'));
        $this->assertSame([], $processes->calls);
        $this->assertSame(HealthCheckJob::class, config('Jobs')->handlers[HealthCheckJob::TYPE]);

        AppServices::resetSingle('processRunner');
    }

    public function testTheWorkerRecordsTheCheckAndThePageShowsItInTheReadersLanguage(): void
    {
        $doctor = new Doctor([new FakeCheck([
            CheckResult::failed(Text::of('Admin.doctor.processes.worker'), Text::of('Admin.doctor.missing', ['<token-123456>'])),
        ])], ['token-123456']);
        AppServices::injectMock('doctor', $doctor);
        Services::healthReports()->request();

        $outcome = (new Worker(service('jobQueue'), config('Jobs'), $this->db))->runNext(['default'], static fn (): bool => false);
        AppServices::resetSingle('doctor');

        $this->assertSame(JobStatus::Done, $outcome->status);
        $this->watchAs($this->admin);
        $english = $this->body('admin/health');
        $this->assertStringContainsString('missing: &lt;[redacted]&gt;', $english);
        $this->assertStringNotContainsString('token-123456', $english);
        $this->assertStringNotContainsString('token-123456', (string) $this->db->table('health_reports')->get()->getRow()->results);

        service('profiles')->update($this->admin, ['locale' => 'ro']);
        $this->assertStringContainsString('lipsesc: &lt;[redacted]&gt;', $this->body('admin/health'));
    }

    /**
     * The whole settings form, with some fields changed.
     *
     * @param array<string, string> $changes
     *
     * @return array<string, string>
     */
    private function settings(array $changes): array
    {
        return $changes + array_map(strval(...), Services::serverSettings(false)->values());
    }
}
