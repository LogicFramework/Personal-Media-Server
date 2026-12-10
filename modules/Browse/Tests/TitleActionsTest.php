<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use Modules\Browse\Tests\Support\BrowseTestCase;
use Modules\Metadata\Config\Metadata;

/**
 * Rescan and metadata refresh from a title page: both only queue a job; rescan
 * for whoever manages the library, refresh for administrators.
 *
 * @internal
 */
final class TitleActionsTest extends BrowseTestCase
{
    protected function tearDown(): void
    {
        config(Metadata::class)->tmdbToken = '';

        parent::tearDown();
    }

    public function testRescanIsForThoseWhoManageTheLibrary(): void
    {
        $amber = $this->movie('Amber');
        $path  = "titles/{$amber['id']}";
        $this->db->table('jobs')->truncate();

        service('libraryAccess')->share($this->actorOf($this->ana), $this->films->id, true, []);
        $this->watchAs($this->bob);
        $this->assertStringNotContainsString("{$path}/rescan", $this->page($path));
        $this->submit("{$path}/rescan")->assertStatus(403);
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());

        $this->watchAs($this->ana);
        $this->assertStringContainsString("{$path}/rescan", $this->page($path));
        $this->submit("{$path}/rescan")->assertRedirect();
        $this->submit("{$path}/rescan")->assertRedirect();
        $this->assertSame(['scan_library'], array_column($this->db->table('jobs')->get()->getResultArray(), 'type'));

        $secret = $this->movie('Dune', $this->bobs);
        $this->assertSubmitNotFound("titles/{$secret['id']}/rescan", []);
    }

    public function testRefreshIsForAdministrators(): void
    {
        $amber = $this->movie('Amber');
        $path  = "titles/{$amber['id']}";
        $this->describe($amber['id'], ['metadata_status' => 'matched', 'tmdb_id' => 11]);
        config(Metadata::class)->tmdbToken = 'fake-token-for-tests-0123456789';
        $this->db->table('jobs')->truncate();

        $this->watchAs($this->ana);
        $this->assertStringNotContainsString("{$path}/refresh", $this->page($path));
        $this->submit("{$path}/refresh")->assertStatus(403);
        $this->assertSame(0, $this->db->table('jobs')->countAllResults());

        $this->watchAs($this->admin);
        $this->assertStringContainsString("{$path}/refresh", $this->page($path));
        $this->submit("{$path}/refresh")->assertRedirect();
        $this->assertSame(['fetch_metadata'], array_column($this->db->table('jobs')->get()->getResultArray(), 'type'));
        $this->assertSubmitNotFound('titles/999999/refresh', []);

        config(Metadata::class)->tmdbToken = '';
        $this->assertStringNotContainsString("{$path}/refresh", $this->page($path));
        $this->assertSubmitNotFound("{$path}/refresh", []);
    }
}
