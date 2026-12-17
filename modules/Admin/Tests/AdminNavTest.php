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
        ];

        foreach ($pages as $path => $label) {
            $body = $this->body($path);

            $this->assertStringContainsString('class="pms-adminnav"', $body, $path);
            $this->assertStringContainsString('id="pms-adminmenu"', $body, $path);
            $this->assertSame(1, substr_count($body, 'aria-current="page">' . lang($label) . '</a>'), $path);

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
}
