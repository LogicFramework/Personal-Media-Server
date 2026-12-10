<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Autoload\ModuleFileLocator;
use CodeIgniter\Autoloader\FileLocator;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The locator may only skip modules that cannot hold a file: for every file the
 * application and its modules have, it must find what the framework's finds.
 *
 * @internal
 */
final class ModuleFileLocatorTest extends CIUnitTestCase
{
    public function testItFindsEverythingTheFrameworkLocatorFinds(): void
    {
        $framework = new FileLocator(service('autoloader'));
        $ours      = new ModuleFileLocator(service('autoloader'));

        foreach ($this->paths() as $path) {
            $this->assertSame($framework->search($path), $ours->search($path), $path);
        }
    }

    public function testTheApplicationUsesIt(): void
    {
        $this->assertInstanceOf(ModuleFileLocator::class, service('locator'));
    }

    /** @return list<string> every path searched for, and every file a module has */
    private function paths(): array
    {
        $paths = ['Helpers/url_helper', 'Helpers/auth_helper', 'Config/Settings', 'Config/Factory', 'Language/en/App', 'Language/ro/Validation'];

        foreach (array_keys(ModuleFileLocator::CONFIG_FILES) as $name) {
            $paths[] = 'Config/' . $name;
        }

        foreach (['Config/*', 'Helpers/*', 'Language/*/*'] as $pattern) {
            foreach (glob(ROOTPATH . 'modules/*/' . $pattern . '.php') ?: [] as $file) {
                $paths[] = preg_replace('#^.*/modules/[^/]+/#', '', str_replace('\\', '/', $file));
            }
        }

        return array_values(array_unique($paths));
    }
}
