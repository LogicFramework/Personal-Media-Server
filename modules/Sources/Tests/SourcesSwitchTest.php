<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Sources\Config\Sources;

/**
 * EXT-01: the module is optional and disabled by default; disabled, it shows
 * nothing, schedules nothing and is not known to the core.
 *
 * @internal
 */
final class SourcesSwitchTest extends AdminTestCase
{
    protected function tearDown(): void
    {
        config(Sources::class)->enabled = false;
        Services::resetSingle('routes');
        Services::resetSingle('router');

        parent::tearDown();
    }

    public function testItIsDisabledUnlessTheOperatorTurnsItOn(): void
    {
        $this->assertFalse((new Sources())->enabled);
    }

    public function testDisabledItsAddressesAreNotFound(): void
    {
        $this->watchAs($this->admin);
        $this->expectException(PageNotFoundException::class);

        $this->api('GET', 'api/v1/admin/sources/status');
    }

    public function testEnabledOnlyAdministratorsCanAskForItsStatus(): void
    {
        $this->enable();

        $this->api('GET', 'api/v1/admin/sources/status')->assertStatus(401);

        $this->watchAs($this->ana);
        $this->api('GET', 'api/v1/admin/sources/status')->assertStatus(403);

        $this->watchAs($this->admin);
        $response = $this->api('GET', 'api/v1/admin/sources/status');
        $response->assertStatus(200);
        $this->assertSame(['enabled' => true, 'sources' => 0], $this->json($response));
    }

    public function testDisabledItAddsNoJobsOrSchedules(): void
    {
        $jobs = config('Jobs');

        foreach ([...array_keys($jobs->handlers), ...array_keys($jobs->schedule)] as $name) {
            $this->assertStringNotContainsString('source', (string) $name);
        }
    }

    public function testNoCoreCodeKnowsTheModule(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['app', 'modules/Identity', 'modules/Jobs', 'modules/Library', 'modules/Catalog', 'modules/Metadata', 'modules/Playback', 'modules/Activity', 'modules/Browse', 'modules/Subtitles', 'modules/Admin'] as $folder) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/{$folder}", \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), 'Tests')) {
                    $this->assertStringNotContainsString('Modules\Sources', (string) file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }
    }

    private function enable(): void
    {
        config(Sources::class)->enabled = true;
        Services::resetSingle('routes');
        Services::resetSingle('router');
        Services::routes()->loadRoutes();
    }
}
