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

    /** Nginx writes the access log; the patterns of its map are applied here. */
    public function testPairingCodesNeverReachTheAccessLog(): void
    {
        $config = file_get_contents(ROOTPATH . 'deploy/nginx/pms-http.conf');
        $this->assertSame(1, preg_match('/map \$request_uri \$pms_log_uri \{(.*?)^\}/ms', $config, $map));
        preg_match_all('/^\s*"~(.+?)"\s+"(.*?)";\r?$/m', $map[1], $rules, PREG_SET_ORDER);

        $logged = static function (string $uri) use ($rules): string {
            // As Nginx: the first pattern that matches gives the value.
            foreach ($rules as [, $pattern, $value]) {
                if (preg_match('#' . $pattern . '#', $uri, $found) === 1) {
                    return preg_replace_callback('/\$\{(\w+)\}/', static fn (array $name): string => $found[$name[1]], $value);
                }
            }

            return $uri;
        };

        foreach (
            [
            '/pair?code=BCDF-GHJK'           => '/pair?code=[redacted]',
            '/pair?code=bcdf+ghjk'           => '/pair?code=[redacted]',
            '/pair/?code=BCDFGHJK'           => '/pair/?code=[redacted]',
            '/index.php/pair?code=BCDF-GHJK' => '/index.php/pair?code=[redacted]',
            '//pair?code=BCDF-GHJK'          => '//pair?code=[redacted]',
            '/pair?x=1&code=BCDF-GHJK&y=2'   => '/pair?x=1&code=[redacted]',
            '/pair?code=BCDF&code=GHJK-LMNP' => '/pair?code=[redacted]',
            // Nothing else changes.
            '/pair'                          => '/pair',
            '/search?code=BCDF-GHJK'         => '/search?code=BCDF-GHJK',
            ] as $uri => $expected
        ) {
            $this->assertSame($expected, $logged($uri), $uri);
        }
    }
}
