<?php

declare(strict_types=1);

namespace Modules\Jobs\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Jobs\Services\LogPruner;

/**
 * @internal
 */
final class LogPrunerTest extends CIUnitTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/pms-logs-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->dir);

        parent::tearDown();
    }

    public function testOnlyDatedLogFilesOlderThanTheRetentionAreDeleted(): void
    {
        $files = ['log-2026-01-01.log', 'log-2026-11-09.log', 'log-2026-11-10.log', 'log-2026-12-10.log', 'log-old.log', 'index.html', 'log-2020-01-01.log.bak'];

        foreach ($files as $file) {
            file_put_contents("{$this->dir}/{$file}", 'x');
        }

        $deleted = (new LogPruner($this->dir, 30))->prune(strtotime('2026-12-10 12:00:00'));

        $this->assertSame(2, $deleted);
        $this->assertSame(
            ['index.html', 'log-2020-01-01.log.bak', 'log-2026-11-10.log', 'log-2026-12-10.log', 'log-old.log'],
            array_map(basename(...), glob($this->dir . '/*') ?: []),
        );
    }

    public function testZeroKeepsEverything(): void
    {
        file_put_contents("{$this->dir}/log-2000-01-01.log", 'x');

        $this->assertSame(0, (new LogPruner($this->dir, 0))->prune());
        $this->assertFileExists("{$this->dir}/log-2000-01-01.log");
    }
}
