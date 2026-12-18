<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\ApiTestCase;

/**
 * A title whose files were all deleted from the disk is no longer listed, but its catalog
 * entry and watch data stay (rule 7), and it is listed again when a file comes back.
 *
 * @internal
 */
final class GoneTitlesTest extends ApiTestCase
{
    public function testAShowWithoutAPresentFileIsNotListed(): void
    {
        $gone = $this->show('Palace Years', ['1x1', '1x2']);
        $kept = $this->show('River Town', ['1x1']);
        $this->watchAs($this->ana);
        $this->watch($gone['files']['1x1'], 590_000);
        $files = array_values(array_unique($gone['files']));
        $this->db->table('media_files')->whereIn('id', $files)->update(['status' => 'missing', 'missing_since' => '2026-12-01 00:00:00']);

        foreach (['shows', '/', 'search?q=palace'] as $path) {
            $this->assertStringNotContainsString('Palace Years', $this->page($path), $path);
        }

        $this->assertStringContainsString('River Town', $this->page('shows'));
        $this->seeInDatabase('titles', ['id' => $gone['id']]);
        $this->seeInDatabase('watch_history', ['title_id' => $gone['episodes']['1x1']]);

        $this->db->table('media_files')->where('id', $files[0])->update(['status' => 'present', 'missing_since' => null]);
        $this->assertStringContainsString('Palace Years', $this->page('shows'));
    }
}
