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

    public function testPictureAddressesNeverReachTheLogFile(): void
    {
        $signed = 'pmsa_5_7_1796601600_' . str_repeat('a1', 32);

        $this->assertSame('Route: artwork/[redacted]', RedactingFileHandler::redact("Route: artwork/{$signed}"));
    }

    public function testPictureAddressesNeverReachTheAccessLog(): void
    {
        foreach (
            [
            '/artwork/pmsa_1_2_3_ab'                       => '/artwork/[redacted]',
            '/index.php/artwork/pmsa_1_2_3_ab'             => '/index.php/artwork/[redacted]',
            '/artwork/pmsa_1_2_3_ab?x=pmsa_4_5_6_cd'       => '/artwork/[redacted]',
            // The rule for playback tokens comes first and must not keep an address.
            '/artwork/pmsa_1_2_3_ab?x=pmsg_secret'         => '/artwork/[redacted]',
            '/stream/pmsg_secret/file?x=pmsa_1_2_3_ab&y=1' => '/stream/[redacted]/file?x=',
            '/stream/pmsg_secret/file'                     => '/stream/[redacted]/file',
            ] as $uri => $expected
        ) {
            $this->assertSame($expected, $this->logged($uri), $uri);
        }
    }

    public function testOtherOriginsMayReadSignedPictures(): void
    {
        $config = file_get_contents(ROOTPATH . 'deploy/nginx/pms-http.conf');
        $this->assertSame(1, preg_match('/map \$request_uri \$pms_cors_origin \{(.*?)^\}/ms', $config, $map));

        // Nginx drops the header PHP sends when it delivers the file.
        $this->assertSame(1, preg_match('#^\s*"~(\^/artwork/[^"]+)"\s+"\*";\r?$#m', $map[1], $rule));

        // A signed address and nothing else that merely starts like one.
        foreach (
            [
                '/artwork/pmsa_1_2_3_ab'             => 1,
                '/artwork/pmsa_1_2_3_ab?x=1'         => 1,
                '/artwork/'                          => 0,
                '/artwork/pmsa_1_2_3_ab/../../login' => 0,
                '/artwork/..%2flogin'                => 0,
            ] as $uri => $allowed
        ) {
            $this->assertSame($allowed, preg_match('#' . $rule[1] . '#', $uri), $uri);
        }
        $this->assertMatchesRegularExpression('/^\s*default\s+"";\r?$/m', $map[1]);
    }

    /** Nginx writes the access log; the patterns of its map are applied here. */
    public function testPairingCodesNeverReachTheAccessLog(): void
    {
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
            $this->assertSame($expected, $this->logged($uri), $uri);
        }
    }

    /** What the access log gets for a request. */
    private function logged(string $uri): string
    {
        $config = file_get_contents(ROOTPATH . 'deploy/nginx/pms-http.conf');
        $this->assertSame(1, preg_match('/map \$request_uri \$pms_log_uri \{(.*?)^\}/ms', $config, $map));
        preg_match_all('/^\s*"~(.+?)"\s+"(.*?)";\r?$/m', $map[1], $rules, PREG_SET_ORDER);

        // As Nginx: the first pattern that matches gives the value.
        foreach ($rules as [, $pattern, $value]) {
            if (preg_match('#' . $pattern . '#', $uri, $found) === 1) {
                return preg_replace_callback('/\$\{(\w+)\}/', static fn (array $name): string => $found[$name[1]], $value);
            }
        }

        return $uri;
    }
}
