<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * compose.image.yaml runs the published image with the same network settings as the file that builds it.
 *
 * @internal
 */
final class ComposeImageTest extends CIUnitTestCase
{
    public function testItHasTheNetworkSettingsOfTheSourceFile(): void
    {
        $image = $this->lines('compose.image.yaml');

        foreach (['PMS_BIND', 'PMS_HTTPS_PORT', 'PMS_BASE_URL', 'PMS_TLS_DOMAIN', 'PMS_TLS_INTERNAL', 'PMS_TRUSTED_PROXIES', 'PMS_ENV_FILE'] as $name) {
            $wanted = array_filter($this->lines('compose.prod.yaml'), static fn (string $line): bool => str_contains($line, '${' . $name));

            $this->assertNotSame([], $wanted, $name);

            foreach ($wanted as $line) {
                $this->assertContains($line, $image, "compose.image.yaml lacks: {$line}");
            }
        }
    }

    public function testItStillBuildsNothingAndKeepsTheProjectName(): void
    {
        $image = $this->lines('compose.image.yaml');

        $this->assertContains('name: pms-server', $image);
        $this->assertContains('image: ghcr.io/logicframework/personal-media-server:${PMS_VERSION:-latest}', $image);
        $this->assertNotContains('build:', $image);
    }

    /**
     * @return list<string> the lines without comments and indentation
     */
    private function lines(string $file): array
    {
        $lines = [];

        foreach (explode("\n", (string) file_get_contents(ROOTPATH . $file)) as $line) {
            $line = trim((string) preg_replace('/(^|\s)#.*$/', '', $line));

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
