<?php

declare(strict_types=1);

namespace Tests\feature;

use App\Log\RedactingFileHandler;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class LogRedactionTest extends CIUnitTestCase
{
    public function testPlaybackTokensNeverReachTheLogFile(): void
    {
        $directory = sys_get_temp_dir() . '/pms-log-' . bin2hex(random_bytes(6)) . '/';
        mkdir($directory);
        $token = 'pmsg_' . str_repeat('s3cr3t', 7) . 'X';

        (new RedactingFileHandler(['handles' => ['critical'], 'path' => $directory]))
            ->handle('critical', "RuntimeException [Method: GET, Route: stream/{$token}/file]");

        $files = glob($directory . '*');
        $log   = file_get_contents($files[0]);
        unlink($files[0]);
        rmdir($directory);

        $this->assertStringContainsString('stream/[redacted]/file', $log);
        $this->assertStringNotContainsString('s3cr3t', $log);
    }
}
