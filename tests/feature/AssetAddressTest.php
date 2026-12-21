<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The addresses of scripts and stylesheets carry the version of the files in their path
 * (asset() in app/Common.php), so that a module's relative imports carry it too.
 *
 * @internal
 */
final class AssetAddressTest extends CIUnitTestCase
{
    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '' && is_dir($this->root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    public function testAScriptOrStylesheetGetsTheVersionInItsPath(): void
    {
        $version = asset_version();

        $this->assertGreaterThan(0, $version);
        $this->assertSame("/assets/v{$version}/js/app.js", asset('/assets/js/app.js'));
        $this->assertSame("/assets/v{$version}/css/app.css", asset('/assets/css/app.css'));
        $this->assertSame('/manifest.json', asset('/manifest.json'));
    }

    public function testTheVersionIsTheNewestScriptOrStylesheetAnywhereBelow(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-assets-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/js/player', 0777, true);
        mkdir($this->root . '/css', 0777, true);
        mkdir($this->root . '/vendor', 0777, true);

        touch($this->root . '/js/app.js', 1_700_000_000);
        touch($this->root . '/js/player/player.js', 1_700_000_500);
        touch($this->root . '/css/app.css', 1_700_000_100);
        // Only js/ and css/ count.
        touch($this->root . '/vendor/lib.js', 1_800_000_000);

        $this->assertSame(1_700_000_500, asset_version($this->root));
    }
}
