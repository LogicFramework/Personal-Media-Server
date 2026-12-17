<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Tests\Support\AdminTestCase;

/**
 * The menu of the administration pages: one for all of them, with the page in view marked.
 *
 * @internal
 */
final class AdminNavTest extends AdminTestCase
{
    public function testEveryAdministrationPageCarriesTheSameMenuWithItsOwnEntryMarked(): void
    {
        $this->watchAs($this->admin);
        $pages = [
            'admin' => 'Admin.web.sections.overview',
            'admin/users' => 'Admin.web.sections.users',
            'admin/jobs' => 'Admin.web.sections.jobs',
            'admin/health' => 'Admin.web.sections.health',
            'admin/server' => 'Admin.web.sections.server',
            'admin/settings' => 'Admin.web.sections.settings',
            // Pages of other modules that belong to the administration.
            'admin/folders' => 'Admin.web.sections.folders',
            'admin/review' => 'Admin.web.sections.review',
            'admin/files' => 'Admin.web.sections.review',
        ];

        foreach ($pages as $path => $label) {
            $body = $this->body($path);

            $this->assertStringContainsString('class="pms-adminnav"', $body, $path);
            $this->assertStringContainsString('id="pms-adminmenu"', $body, $path);
            $this->assertSame(1, preg_match_all('~aria-current="page">\s*<svg.*?</svg>\s*<span class="pms-adminnav-label">' . preg_quote(lang($label), '~') . '</span>~s', $body), $path);

            foreach (['/admin/users', '/admin/jobs', '/admin/health', '/admin/server', '/admin/settings', '/admin/streams'] as $href) {
                $this->assertStringContainsString('href="' . esc($href, 'attr') . '"', $body, "{$path} lacks {$href}");
            }
        }
    }

    public function testThePageStillTellsWhereTheMenuIsOnASmallScreen(): void
    {
        $this->watchAs($this->admin);

        $body = $this->body('admin/jobs');

        $this->assertStringContainsString('data-bs-target="#pms-adminmenu"', $body);
        $this->assertStringContainsString(lang('Admin.web.nav') . ': ' . lang('Admin.web.sections.jobs'), $body);
    }

    public function testTheOverviewSaysWhatNeedsAttentionAndTheMenuMarksIt(): void
    {
        $this->watchAs($this->admin);

        // Nothing has run yet: no health check, and the setup is open.
        $body = $this->body('admin');
        $this->assertStringContainsString(lang('Admin.overview.attention'), $body);
        $this->assertStringContainsString(lang('Admin.overview.noCheck'), $body);

        $this->db->table('jobs')->insert([
            'type' => 'scan_library', 'queue' => 'default', 'status' => 'failed', 'payload' => '{}', 'priority' => 0,
            'attempts' => 1, 'max_attempts' => 1, 'available_at' => gmdate('Y-m-d H:i:s'), 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $body = $this->body('admin');
        $this->assertStringContainsString(lang('Admin.overview.failedJobs', [1]), $body);
        $this->assertStringContainsString('pms-adminnav-badge', $body);
        $this->assertStringContainsString(lang('Admin.web.needsAttention'), $body);
    }
}
