<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Config\Pms;
use Modules\Admin\Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Metadata\Config\Metadata;

/**
 * The checklist for a new installation: it reports, it never changes anything.
 *
 * @internal
 */
final class SetupChecklistTest extends AdminTestCase
{
    public function testItReportsEveryStepAndTheDashboardPointsToIt(): void
    {
        $this->watchAs($this->admin);
        config(Metadata::class)->tmdbToken = '';

        $state = Services::setupChecklist()->state();

        $this->assertTrue($state['roots']);
        $this->assertTrue($state['library']);
        $this->assertFalse($state['tmdb']);
        $this->assertNull($state['health']);

        $page = $this->body('admin/setup');
        $this->assertStringContainsString('Setup checklist', $page);
        $this->assertStringContainsString('name="tmdb_token"', $page);
        $this->assertStringContainsString('Optional', $page);
    }

    public function testWithoutAMediaFolderThatStepIsOpenAndTheDashboardSaysSo(): void
    {
        $this->watchAs($this->admin);
        config(Pms::class)->mediaRoots = '';
        $this->freshServices();

        $this->assertFalse(Services::setupChecklist()->state()['roots']);
        $this->assertFalse(Services::setupChecklist()->isComplete());
        $this->assertStringContainsString(lang('Admin.overview.setupOpen'), $this->body('admin'));
        $this->assertStringContainsString(lang('Admin.setup.steps.roots.todoText'), $this->body('admin/setup'));
    }

    public function testATokenIsNeverShownOnThePage(): void
    {
        $this->watchAs($this->admin);
        config(Metadata::class)->tmdbToken = 'Sup3r-Secret-Token-Value';

        $page = $this->body('admin/setup');

        $this->assertTrue(Services::setupChecklist()->state()['tmdb']);
        $this->assertStringNotContainsString('Sup3r-Secret-Token-Value', $page);
    }

    public function testMembersAreRefused(): void
    {
        $this->watchAs($this->ana);

        $this->assertSame(403, $this->visit('admin/setup')->response()->getStatusCode());
    }
}
