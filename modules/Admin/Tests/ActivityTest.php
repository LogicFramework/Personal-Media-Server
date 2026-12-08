<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use App\Database\Dialect;
use Modules\Admin\Tests\Support\AdminTestCase;

/**
 * What an administrator is shown about the work the server does in the
 * background.
 *
 * @internal
 */
final class ActivityTest extends AdminTestCase
{
    public function testShowsWhatRunsWhatWaitsAndHowFarEachLibraryHasCome(): void
    {
        $queue = service('jobQueue');
        $queue->push('scan_library', ['library_id' => $this->films->id, 'kind' => 'full', 'accept_empty' => false]);
        $queue->push('catalog_link', ['library_id' => $this->films->id]);
        $queue->push('catalog_link', ['library_id' => $this->films->id]);
        $running = $queue->reserve();
        $this->db->query('UPDATE jobs SET progress = 40, heartbeat_at = now() WHERE id = ?', [$running->id]);

        $activity = service('activity')->snapshot();

        $this->assertCount(1, $activity['running']);
        $this->assertSame(40, $activity['running'][0]['progress']);
        $this->assertStringContainsString($this->films->name, $activity['running'][0]['label']);
        $this->assertFalse($activity['running'][0]['quiet']);
        $this->assertSame(2, $activity['waiting']);
        $this->assertContains(2, array_column($activity['waitingBy'], 'count'));
        $this->assertContains($this->films->name, array_column($activity['libraries'], 'name'));
    }

    public function testSaysWhatARunningJobIsDoing(): void
    {
        $queue = service('jobQueue');
        $queue->push('scan_library', ['library_id' => $this->films->id, 'kind' => 'full', 'accept_empty' => false]);
        $job = $queue->reserve();
        $queue->heartbeat($job, 30, 'reading|340|1017');

        $this->assertSame(lang('Admin.activity.notes.reading', ['340', '1017']), service('activity')->snapshot()['running'][0]['doing']);

        $queue->heartbeat($job, 30, 'a note from a newer version|1');

        $this->assertSame('', service('activity')->snapshot()['running'][0]['doing']);
    }

    public function testAJobThatStoppedReportingIsCalledQuiet(): void
    {
        $queue = service('jobQueue');
        $queue->push('scan_library', ['library_id' => $this->films->id, 'kind' => 'full', 'accept_empty' => false]);
        $job = $queue->reserve();
        $this->db->query('UPDATE jobs SET heartbeat_at = ' . Dialect::of($this->db)->nowMinus('seconds') . ' WHERE id = ?', [200, $job->id]);

        $activity = service('activity')->snapshot();

        $this->assertTrue($activity['running'][0]['quiet']);
        $this->assertFalse($activity['running'][0]['stalled']);
        $this->assertSame('attention', $activity['state']);

        $this->db->query('UPDATE jobs SET heartbeat_at = ' . Dialect::of($this->db)->nowMinus('seconds') . ' WHERE id = ?', [3600, $job->id]);

        $this->assertTrue(service('activity')->snapshot()['running'][0]['stalled']);
    }

    public function testTheStatusAnswerIsJsonAndTheJobsPageCarriesThePanel(): void
    {
        $this->watchAs($this->admin);

        $response = $this->visit('admin/jobs/status?panel=1');
        $response->assertStatus(200);
        $body = json_decode((string) $response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertContains($body['state'], ['idle', 'working', 'attention']);
        $this->assertNotSame('', $body['summary']);
        $this->assertStringContainsString(lang('Admin.activity.now'), $body['panel']);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));

        $short = json_decode((string) $this->visit('admin/jobs/status')->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('panel', $short);

        $this->assertStringContainsString('data-activity-panel', $this->body('admin/jobs'));
    }

    public function testOnlyAdministratorsAreOfferedTheIndicator(): void
    {
        $this->watchAs($this->ana);
        $this->assertStringNotContainsString('data-activity-pill', $this->body('libraries'));

        $this->watchAs($this->admin);
        $this->assertStringContainsString('data-activity-pill', $this->body('libraries'));
    }
}
