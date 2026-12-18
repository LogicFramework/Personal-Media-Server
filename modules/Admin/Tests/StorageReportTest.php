<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Activity\Tests\Support\ActivityTestCase;

/**
 * The disk space each movie and show takes, and who watched all of it. Nothing is deleted.
 *
 * @internal
 */
final class StorageReportTest extends ActivityTestCase
{
    private function sizeOf(int $fileId, int $bytes): void
    {
        $this->db->table('media_files')->where('id', $fileId)->update(['size_bytes' => $bytes]);
    }

    private function watched(int $titleId, int $profileId): void
    {
        $this->db->table('playback_progress')->insert([
            'profile_id' => $profileId, 'title_id' => $titleId, 'position_ms' => 0, 'state' => 'watched',
            'play_count' => 1, 'last_played_at' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
    }

    public function testTitlesAreListedLargestFirstWithWhoWatchedThemToTheEnd(): void
    {
        $movie = $this->movie('Small Film');
        $this->sizeOf($movie['file'], 2 * 1024 ** 3);
        // Two episodes share a file: it counts once.
        $show = $this->show('Big Show', ['1x1', '1x2+1x3']);
        $this->sizeOf($show['files']['1x1'], 3 * 1024 ** 3);
        $this->sizeOf($show['files']['1x2'], 4 * 1024 ** 3);
        // A file that is gone takes no room.
        $gone = $this->movie('Gone Film');
        $this->db->table('media_files')->where('id', $gone['file'])->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00+00', 'size_bytes' => 9 * 1024 ** 3]);

        $profiles = array_map('intval', array_column($this->db->table('profiles')->select('id')->get()->getResultArray(), 'id'));
        $this->assertGreaterThanOrEqual(2, count($profiles));

        foreach ($profiles as $profile) {
            $this->watched($movie['id'], $profile);
        }

        // One profile saw every episode of the show, another only the first.
        foreach (['1x1', '1x2', '1x3'] as $code) {
            $this->watched($show['episodes'][$code], $profiles[0]);
        }

        $this->watched($show['episodes']['1x1'], $profiles[1]);

        $report = service('storageReport')->titles();
        $this->assertSame(['Big Show', 'Small Film'], array_column($report['titles'], 'name'));
        $this->assertSame([7 * 1024 ** 3, 2 * 1024 ** 3], array_column($report['titles'], 'bytes'));
        $this->assertSame([2, 1], array_column($report['titles'], 'files'));
        $this->assertSame([1, count($profiles)], array_column($report['titles'], 'watchedBy'));
        $this->assertSame(9 * 1024 ** 3, $report['bytes']);

        $this->assertSame(['Small Film'], array_column(service('storageReport')->titles(true)['titles'], 'name'));
    }

    public function testOnlyAdministratorsSeeThePage(): void
    {
        $this->movie('Small Film');

        $this->watchAs($this->admin);
        $page = (string) $this->visit('/admin/storage')->response()->getBody();
        $this->assertStringContainsString('Small Film', $page);
        $this->assertStringContainsString('aria-current="page">', $page);

        $this->watchAs($this->ana);
        $this->assertNotSame(200, $this->visit('/admin/storage')->response()->getStatusCode());
    }
}
