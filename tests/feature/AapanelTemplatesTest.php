<?php

declare(strict_types=1);

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The aaPanel templates cannot be tried here; this keeps what they name real
 * (docs/DEPLOYMENT.md).
 *
 * @internal
 */
final class AapanelTemplatesTest extends CIUnitTestCase
{
    public function testEveryCommandAndFileTheTemplatesNameExists(): void
    {
        $commands = service('commands')->getCommands();
        $text     = '';

        foreach (glob(ROOTPATH . 'deploy/aapanel/*/*') ?: [] as $file) {
            $text .= file_get_contents($file);
        }

        preg_match_all('/php spark ([a-z]+:[a-z-]+)/', $text, $named);
        $this->assertSame(['jobs:schedule', 'jobs:work', 'stream:supervise'], $this->sorted($named[1]));

        foreach ($named[1] as $command) {
            $this->assertArrayHasKey($command, $commands);
        }

        preg_match_all('~/etc/nginx/pms/(pms[a-z-]*\.conf)~', $text, $includes);
        $this->assertNotSame([], $includes[1]);

        foreach ($includes[1] as $include) {
            $this->assertFileExists(ROOTPATH . 'deploy/nginx/' . $include);
        }

        $this->assertFileExists(ROOTPATH . 'deploy/backup/pms-backup.sh');
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
