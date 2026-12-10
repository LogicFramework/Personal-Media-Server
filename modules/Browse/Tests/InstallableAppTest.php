<?php

declare(strict_types=1);

namespace Modules\Browse\Tests;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The web manifest and its icons are static files, which Nginx serves without
 * PHP and so without sign-in.
 *
 * @internal
 */
final class InstallableAppTest extends CIUnitTestCase
{
    public function testTheManifestAndEveryIconItNamesAreStaticFiles(): void
    {
        $manifest = json_decode((string) file_get_contents(FCPATH . 'manifest.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('/', $manifest['start_url']);

        foreach ($manifest['icons'] as $icon) {
            $file = FCPATH . ltrim($icon['src'], '/');
            $this->assertFileExists($file);

            if ($icon['type'] === 'image/png') {
                [$width, $height] = getimagesize($file);
                $this->assertSame($icon['sizes'], "{$width}x{$height}");
            }
        }

        $this->assertSame([180, 180], array_slice(getimagesize(FCPATH . 'apple-touch-icon.png'), 0, 2));
    }

    public function testNoServiceWorkerIsRegistered(): void
    {
        foreach (glob(FCPATH . 'assets/js/{,*/}*.js', GLOB_BRACE) as $script) {
            $this->assertStringNotContainsString('serviceWorker.register', (string) file_get_contents($script), $script);
        }
    }
}
