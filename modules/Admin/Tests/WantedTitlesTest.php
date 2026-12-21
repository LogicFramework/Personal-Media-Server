<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\TitleKind;

/**
 * The titles members want on the server, on the administrator's requests page, without names
 * (docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §6, §10).
 *
 * @internal
 */
final class WantedTitlesTest extends ActivityTestCase
{
    private function body(string $path): string
    {
        $response = $this->visit($path);
        $response->assertStatus(200);

        return (string) $response->response()->getBody();
    }

    public function testTheAdministratorSeesWhatMembersWantAndHowMany(): void
    {
        service('metadataRepository')->saveCandidates(
            [new CandidateRecord(TitleKind::Movie, 604, 'The Matrix Reloaded', '2003-05-15', null, null, [28], 7.1, 12694, 'en')],
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
        $this->db->table('tmdb_candidates')->where('tmdb_id', 604)->update(['imdb_id' => 'tt0234215']);
        $marks = service('tasteMarks');
        $marks->want($this->profiles[(int) $this->ana->id]->id, 'movie', 604);
        $marks->want($this->profiles[(int) $this->bob->id]->id, 'movie', 604);
        $marks->want($this->profiles[(int) $this->bob->id]->id, 'show', 777);

        $this->watchAs($this->admin);
        $page = $this->body('admin/requests');

        $this->assertStringContainsString(esc(lang('Admin.requests.wanted.title')), $page);
        $this->assertStringContainsString('Wanted by members', $page);
        $this->assertStringContainsString('2 want it', $page);
        $this->assertStringContainsString('TMDB title 777', $page);
        $this->assertStringContainsString('The Matrix Reloaded (2003)', $page);
        $this->assertStringContainsString(esc(lang('Admin.requests.wanted.count', [2])), $page);
        $this->assertStringContainsString('https://www.imdb.com/title/tt0234215/', $page);
        $this->assertStringContainsString(esc(lang('Discovery.unknownTitle', [777])), $page);
        $this->assertStringContainsString('https://www.themoviedb.org/tv/777', $page);
        // Who wants it is not said.
        $this->assertLessThan(strpos($page, esc(lang('Admin.requests.wanted.title'))), (int) strrpos($page, 'anamaria'));
        $this->assertStringNotContainsString('bogdan', $page);
    }

    public function testAMemberCannotSeeIt(): void
    {
        $this->watchAs($this->ana);

        $this->assertSame(403, $this->visit('admin/requests')->response()->getStatusCode());
    }
}
