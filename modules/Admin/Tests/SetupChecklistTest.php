<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Config\Pms;
use InvalidArgumentException;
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

    public function testItResumesAtTheFirstStepNotDone(): void
    {
        $this->watchAs($this->admin);
        config(Metadata::class)->tmdbToken = '';
        $checklist = Services::setupChecklist();

        // A library exists, no token: the optional steps in order, each until it was passed.
        $this->assertSame('tmdb', $checklist->resumeStep());
        $checklist->pass('tmdb');
        $this->assertSame('devices', $checklist->resumeStep());
        $checklist->pass('devices');
        $this->assertSame('ready', $checklist->resumeStep());

        // Without a library that step comes first, whatever was passed.
        foreach (service('libraries')->all() as $library) {
            service('libraries')->delete($library->id);
        }

        $this->assertSame('library', $checklist->resumeStep());
    }

    public function testASavedTokenCountsAsTheTmdbStep(): void
    {
        $this->watchAs($this->admin);
        config(Metadata::class)->tmdbToken = 'Sup3r-Secret-Token-Value';

        $this->assertSame('devices', Services::setupChecklist()->resumeStep());
    }

    public function testItStaysOpenUntilClosedAndThenNeverOpensAgain(): void
    {
        $this->watchAs($this->admin);

        // An installation that was set up before the assistant existed never sees it by itself.
        $this->assertFalse(Services::setupChecklist()->isOpen());

        Services::setupChecklist()->open();
        $this->freshServices();
        $this->assertTrue(Services::setupChecklist()->isOpen());

        Services::setupChecklist()->close();
        $this->freshServices();

        // Another request reads what was stored.
        $this->assertFalse(Services::setupChecklist()->isOpen());
    }

    public function testWhatWasPassedIsStoredToo(): void
    {
        $this->watchAs($this->admin);
        config(Metadata::class)->tmdbToken = '';

        Services::setupChecklist()->pass('tmdb');
        $this->freshServices();

        $this->assertSame('devices', Services::setupChecklist()->resumeStep());
    }

    public function testPassingAnUnknownStepIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Services::setupChecklist()->pass('library');
    }

    public function testMembersAreRefused(): void
    {
        $this->watchAs($this->ana);

        $this->assertSame(403, $this->visit('admin/setup')->response()->getStatusCode());
    }
}
