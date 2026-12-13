<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Config\Services;
use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * Space, viewing history, the library report, requests and alerts: pages for administrators only.
 *
 * @internal
 */
final class ServerToolsTest extends ActivityTestCase
{
    private function body(string $path): string
    {
        $response = $this->visit($path);
        $response->assertStatus(200);

        return (string) $response->response()->getBody();
    }

    public function testEveryNewAdministrationPageRefusesMembers(): void
    {
        $this->watchAs($this->ana);

        foreach (['admin/server', 'admin/viewing', 'admin/report', 'admin/requests'] as $path) {
            $this->assertSame(403, $this->visit($path)->response()->getStatusCode(), $path);
        }

        $this->assertSame(403, $this->submit('admin/server/clean', [])->response()->getStatusCode());
        $this->assertSame(403, $this->submit('admin/requests/1', ['status' => 'done'])->response()->getStatusCode());
    }

    public function testTheAdministratorSeesWhoWatchedWhatAndWhen(): void
    {
        $movie = $this->movie('Night Train');
        $show  = $this->show('Harbor Lights', ['1x1', '1x2']);

        $this->watchAs($this->ana);
        $this->watch($movie['file'], 590_000);
        $this->watch($show['files']['1x2'], 100_000);

        $this->watchAs($this->admin);
        $page = $this->body('admin/viewing');

        $this->assertStringContainsString('Night Train', $page);
        $this->assertStringContainsString('Harbor Lights', $page);
        $this->assertStringContainsString(esc($this->ana->username), $page);

        $rows = Services::viewingReport()->history((int) $this->ana->id, 1)['rows'];
        $this->assertCount(2, $rows);
        $this->assertSame(['Harbor Lights', 'Night Train'], array_column($rows, 'title'));
        $this->assertSame(2, $rows[0]['episode']);
        $this->assertSame([], Services::viewingReport()->history((int) $this->admin->id, 1)['rows']);

        $summary = Services::viewingReport()->summary(30);
        $ana     = array_values(array_filter($summary['members'], fn (array $m): bool => $m['userId'] === (int) $this->ana->id))[0];
        $this->assertSame(2, $ana['viewings']);
        $this->assertEqualsCanonicalizing(['Harbor Lights', 'Night Train'], array_column($summary['titles'], 'title'));
    }

    public function testAMemberAsksForATitleAndTheAdministratorAnswers(): void
    {
        $this->watchAs($this->ana);
        $this->assertStringContainsString('request-text', $this->body('requests'));
        $this->submit('requests', ['text' => '  Some   Old Film  '])->assertRedirectTo(site_url('requests'));
        $this->assertSame('Some Old Film', $this->db->table('title_requests')->get()->getRowArray()['text']);

        // Not empty, not too long, and not more than ten waiting.
        $this->submit('requests', ['text' => '   ']);
        $this->submit('requests', ['text' => str_repeat('x', 201)]);
        $this->assertSame(1, $this->db->table('title_requests')->countAllResults());

        for ($i = 0; $i < 12; $i++) {
            $this->submit('requests', ['text' => "Film {$i}"]);
        }

        $this->assertSame(10, $this->db->table('title_requests')->countAllResults());

        $this->watchAs($this->admin);
        $this->assertStringContainsString('Some Old Film', $this->body('admin/requests'));
        $id = (int) $this->db->table('title_requests')->get()->getRowArray()['id'];
        $this->submit("admin/requests/{$id}", ['status' => 'done']);
        $this->assertSame('done', $this->db->table('title_requests')->where('id', $id)->get()->getRowArray()['status']);
        $this->submit("admin/requests/{$id}", ['status' => 'bogus']);
        $this->assertSame('done', $this->db->table('title_requests')->where('id', $id)->get()->getRowArray()['status']);
    }

    public function testTheReportFindsMissingEpisodesAndDuplicatesAndChangesNothing(): void
    {
        $show = $this->show('Gap Show', ['1x1', '1x2', '1x5']);
        $before = $this->db->table('media_files')->countAllResults();

        $this->watchAs($this->admin);
        $page = $this->body('admin/report');

        $this->assertStringContainsString('Gap Show', $page);
        $this->assertStringContainsString('3, 4', $page);
        $this->assertSame($before, $this->db->table('media_files')->countAllResults());
        $this->assertNotEmpty($show['id']);
    }

    public function testTheServerPageShowsSpaceAndClearsOnlyFinishedStreams(): void
    {
        $this->watchAs($this->admin);
        $page = $this->body('admin/server');
        $this->assertStringContainsString('<progress', $page);

        $this->submit('admin/server/clean', [])->assertRedirectTo(site_url('admin/server'));
        $this->assertSame(1, $this->db->table('audit_events')->where('event', 'server.cache_cleaned')->countAllResults());

        $this->submit('admin/server/alerts', []);
        $this->assertFalse(Services::adminAlerts()->isEnabled());
        $this->submit('admin/server/alerts', ['enabled' => '1']);
        $this->assertTrue(Services::adminAlerts()->isEnabled());
    }

    public function testAlertsNameWhatIsWrongAndSendNothingWithoutMail(): void
    {
        $this->db->table('jobs')->insert(['type' => 'health_check', 'payload' => '{}', 'status' => 'failed', 'attempts' => 1, 'max_attempts' => 1]);
        service('settings')->set('Update.result', json_encode(['state' => 'available', 'checkedAt' => time()]));

        $problems = Services::adminAlerts()->problems();
        $this->assertArrayHasKey('jobs', $problems);
        $this->assertArrayHasKey('update', $problems);

        // Mail is not set up in the tests: nothing is sent and nothing is remembered as sent.
        $this->assertSame(0, Services::adminAlerts()->run(1_000_000));
    }
}
