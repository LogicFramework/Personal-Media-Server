<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use App\Support\Problem;
use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Text;
use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Admin\Tests\Support\ConfirmationProbe;
use Modules\Identity\Tests\Support\SignedInApp;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\JobStatus;

/**
 * Jobs, scans, streams and health as the app of an administrator uses them.
 *
 * @internal
 */
final class OperationsApiTest extends AdminTestCase
{
    use SignedInApp;

    private const TIMESTAMP = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D';

    private const LONG_ID = '99999999999999999999';

    protected function setUp(): void
    {
        parent::setUp();

        // Not the mark a real worker of this installation leaves.
        config(Jobs::class)->presenceFile = $this->media->path . '/no-worker';
    }

    public function testOverviewCounts(): void
    {
        $token = $this->app($this->admin);

        $this->assertSame(
            ['setup_open' => true, 'accounts' => 3, 'streams' => 0, 'waiting' => 0, 'failed' => 0, 'problems' => null],
            $this->read200($token, 'overview'),
        );
    }

    public function testListsRetriesAndCancelsJobs(): void
    {
        $queue  = service('jobQueue');
        $failed = $queue->push('broken_work', ['library_id' => 7], maxAttempts: 1)->id;
        $queue->fail($queue->reserve(), 'It broke badly.');
        $waiting = $queue->push('later_work', delaySeconds: 3600)->id;
        $token   = $this->app($this->admin);

        $list = $this->read200($token, 'jobs');

        $this->assertSame([$waiting, $failed], array_column($list['data'], 'id'));
        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 2], array_diff_key($list['meta'], ['counts' => 0]));
        $this->assertSame([1, 1], [$list['meta']['counts']['failed'], $list['meta']['counts']['queued']]);
        $job = $list['data'][1];
        $this->assertSame(
            ['id', 'type', 'name', 'details', 'status', 'progress', 'attempts', 'max_attempts', 'cancel_requested', 'error', 'created_at', 'updated_at'],
            array_keys($job),
        );
        $this->assertSame(
            ['broken_work', 'broken_work', [lang('Admin.jobs.detail.deletedLibrary', ['7'])], 'failed', 1, 1, false, 'It broke badly.'],
            [$job['type'], $job['name'], $job['details'], $job['status'], $job['attempts'], $job['max_attempts'], $job['cancel_requested'], $job['error']],
        );
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $job['created_at']);
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $job['updated_at']);

        $filtered = $this->read200($token, 'jobs?status=failed');
        $this->assertSame([[$failed], 1], [array_column($filtered['data'], 'id'), $filtered['meta']['total']]);
        $this->assertCount(2, $this->read200($token, 'jobs?status=nonsense')['data']);
        $this->assertCount(2, $this->read200($token, 'jobs?status[]=failed')['data']);
        $second = $this->read200($token, 'jobs?per_page=1&page=2');
        $this->assertSame([[$failed], 2], [array_column($second['data'], 'id'), $second['meta']['total']]);

        $this->bearer($token, 'POST', "api/v1/admin/jobs/{$failed}/retry")->assertStatus(204);
        $this->bearer($token, 'POST', "api/v1/admin/jobs/{$waiting}/cancel")->assertStatus(204);

        $this->assertSame(JobStatus::Queued, service('jobQueue')->find($failed)->status);
        $this->assertSame(JobStatus::Cancelled, service('jobQueue')->find($waiting)->status);
        $this->assertSame(['job' => $failed, 'type' => 'broken_work'], json_decode($this->audited('job.retried')[0]['context'], true));
        $this->assertSame(['job' => $waiting, 'type' => 'later_work'], json_decode($this->audited('job.cancelled')[0]['context'], true));

        $this->assertProblem($this->bearer($token, 'POST', "api/v1/admin/jobs/{$failed}/retry"), 409, 'job_not_retriable');
        $this->assertProblem($this->bearer($token, 'POST', "api/v1/admin/jobs/{$waiting}/cancel"), 409, 'job_not_cancellable');
        $this->assertCount(1, $this->audited('job.retried'));
        $this->assertCount(1, $this->audited('job.cancelled'));

        foreach (['999', self::LONG_ID] as $unknown) {
            $this->assertProblem($this->bearer($token, 'POST', "api/v1/admin/jobs/{$unknown}/retry"), 404, 'not_found');
            $this->assertProblem($this->bearer($token, 'POST', "api/v1/admin/jobs/{$unknown}/cancel"), 404, 'not_found');
        }
    }

    public function testShowsScanResults(): void
    {
        $this->db->table('scan_runs')->insert(['library_id' => $this->films->id, 'kind' => 'full', 'status' => 'failed', 'files_seen' => 41, 'message' => 'The disk went away.']);
        $token = $this->app($this->admin);

        $list = $this->read200($token, 'scans');

        $this->assertSame(['page' => 1, 'per_page' => 1, 'total' => 1], $list['meta']);
        $scan = $list['data'][0];
        $this->assertSame(
            ['id', 'library_id', 'library_name', 'kind', 'status', 'started_at', 'files_seen', 'files_added', 'files_changed', 'files_moved', 'files_missing', 'errors', 'message'],
            array_keys($scan),
        );
        $this->assertSame(
            [$this->films->id, 'Films of anamaria', 'full', 'failed', 41, 0, 'The disk went away.'],
            [$scan['library_id'], $scan['library_name'], $scan['kind'], $scan['status'], $scan['files_seen'], $scan['errors'], $scan['message']],
        );
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $scan['started_at']);
    }

    public function testShowsWhatTheServerIsDoing(): void
    {
        $queue = service('jobQueue');
        $queue->push('running_work');
        $queue->reserve();
        $queue->push('later_work', delaySeconds: 3600);
        $token = $this->app($this->admin);

        $response = $this->bearer($token, 'GET', 'api/v1/admin/activity');
        $response->assertStatus(200);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        $activity = $this->json($response);

        $this->assertSame(['state', 'summary', 'processes', 'running', 'waiting', 'waiting_by', 'recent', 'libraries'], array_keys($activity));
        $this->assertSame(['id', 'label', 'progress', 'running_for', 'last_sign', 'doing', 'quiet', 'stalled'], array_keys($activity['running'][0]));
        $this->assertSame([1, [['label' => 'later_work', 'count' => 1]]], [$activity['waiting'], $activity['waiting_by']]);

        $glance = $this->bearer($token, 'GET', 'api/v1/admin/activity?glance=1');
        $glance->assertStatus(200);
        $this->assertStringContainsString('no-store', $glance->response()->getHeaderLine('Cache-Control'));
        $this->assertSame(['state', 'summary'], array_keys($this->json($glance)));
    }

    public function testStreamsAreListedAndStopped(): void
    {
        $file = $this->mediaFile('film.mp4');
        $this->watchAs($this->ana);
        $playback = $this->started($file);
        $token    = $this->app($this->admin);

        $list = $this->read200($token, 'playback-sessions');

        $this->assertSame(1, $list['meta']['total']);
        $stream = $list['data'][0];
        $this->assertSame(
            ['id', 'username', 'profile', 'file', 'target', 'mode', 'status', 'started_at', 'seen_at', 'in_use'],
            array_keys($stream),
        );
        $this->assertSame(
            [$playback['id'], 'anamaria', 'Main', 'main:ana/films/film.mp4', 'direct', null, true],
            [$stream['id'], $stream['username'], $stream['profile'], $stream['file'], $stream['mode'], $stream['status'], $stream['in_use']],
        );
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $stream['started_at']);
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $stream['seen_at']);
        $this->assertStringNotContainsString('pmsg_', json_encode($list, JSON_THROW_ON_ERROR));

        $this->bearer($token, 'DELETE', "api/v1/admin/playback-sessions/{$playback['id']}")->assertStatus(204);

        $this->assertRefused($playback['url']);
        $this->assertSame([], $this->read200($token, 'playback-sessions')['data']);
        $this->assertProblem($this->bearer($token, 'DELETE', "api/v1/admin/playback-sessions/{$playback['id']}"), 404, 'not_found');
        $this->assertCount(1, $this->audited('playback.revoked'));
    }

    public function testHealthIsQueuedNotRun(): void
    {
        $token = $this->app($this->admin);

        $this->assertSame(
            ['checked_at' => null, 'requested' => false, 'worker_connected' => false, 'results' => []],
            $this->read200($token, 'health'),
        );

        foreach ([true, false] as $queued) {
            $response = $this->bearer($token, 'POST', 'api/v1/admin/health');
            $response->assertStatus(202);
            $this->assertSame(['queued' => $queued], $this->json($response));
        }

        $this->assertSame(1, $this->db->table('jobs')->where('type', HealthCheckJob::TYPE)->countAllResults());
        $this->assertCount(1, $this->audited('health.requested'));
        $this->assertTrue($this->read200($token, 'health')['requested']);

        Services::healthReports()->record([CheckResult::failed(Text::of('Admin.doctor.processes.worker'), Text::of('Admin.doctor.missing', ['ffmpeg']))]);

        $health = $this->read200($token, 'health');
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $health['checked_at']);
        $this->assertSame(
            [['status' => 'failed', 'name' => lang('Admin.doctor.processes.worker'), 'detail' => lang('Admin.doctor.missing', ['ffmpeg'])]],
            $health['results'],
        );
        $this->assertSame(1, $this->read200($token, 'overview')['problems']);
    }

    public function testARecentPasswordCanBeAskedFor(): void
    {
        $token = $this->app($this->admin);
        $this->withRoutes([
            ['GET', 'api/v1/admin/probe', '\\' . ConfirmationProbe::class . '::index'],
            ['POST', 'api/v1/auth/confirm', '\Modules\Identity\Controllers\Api\SessionController::confirm'],
        ]);

        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/admin/probe'), 403, 'password_confirmation_required');

        $this->confirm($token);
        $this->bearer($token, 'GET', 'api/v1/admin/probe')->assertStatus(204);

        $this->travel(config('Identity')->passwordConfirmationSeconds + 1);
        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/admin/probe'), 403, 'password_confirmation_required');
    }

    public function testAProblemCarriesExtraMembers(): void
    {
        $body = json_decode((string) Problem::response(409, 'taken', 'Taken.', [], ['title_id' => 5, 'code' => 'other'])->getBody(), true);

        $this->assertSame([5, 'taken', 409], [$body['title_id'], $body['code'], $body['status']]);
    }

    public function testResponsesMatchTheDescription(): void
    {
        service('jobQueue')->push('later_work', delaySeconds: 3600);
        $this->db->table('scan_runs')->insert(['library_id' => $this->films->id, 'kind' => 'full']);
        $file = $this->mediaFile('film.mp4');
        $this->watchAs($this->ana);
        $this->started($file);
        $token    = $this->app($this->admin);
        $document = json_decode((string) file_get_contents(ROOTPATH . 'docs/openapi.yaml'), true, 512, JSON_THROW_ON_ERROR);

        foreach (
            [
            'Overview'       => $this->read200($token, 'overview'),
            'Job'            => $this->read200($token, 'jobs')['data'][0],
            'Scan'           => $this->read200($token, 'scans')['data'][0],
            'Activity'       => $this->read200($token, 'activity'),
            'ActivityGlance' => $this->read200($token, 'activity?glance=1'),
            'ActiveStream'   => $this->read200($token, 'playback-sessions')['data'][0],
            'Health'         => $this->read200($token, 'health'),
            ] as $schema => $object
        ) {
            $this->assertSame(array_keys($document['components']['schemas'][$schema]['properties']), array_keys($object), $schema);
        }
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        $response = $this->bearer($token, 'GET', 'api/v1/admin/' . $path);
        $response->assertStatus(200);

        return $this->json($response);
    }
}
