<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Headers added by the shared Nginx includes (NFR-07). The configuration is always
 * checked; real responses only where a web server is reachable, as in the Compose stack.
 *
 * @internal
 */
final class WebServerHeadersTest extends CIUnitTestCase
{
    private const HEADERS = [
        'X-Robots-Tag'           => 'noindex, nofollow, noarchive',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options'        => 'DENY',
        'Referrer-Policy'        => 'no-referrer',
    ];

    public function testTheSharedIncludeSetsEveryHeader(): void
    {
        $include = $this->config('pms-headers.conf');

        foreach (self::HEADERS as $name => $value) {
            $this->assertStringContainsString("add_header {$name} \"{$value}\" always;", $include);
        }

        $this->assertStringContainsString('add_header Strict-Transport-Security $pms_hsts always;', $include);
        $this->assertStringContainsString('add_header Content-Security-Policy $pms_fallback_csp always;', $include);
    }

    /**
     * A deployment must not leave browsers on old scripts and styles: a versioned address never
     * changes, so it may be kept; every other static file is revalidated.
     */
    public function testStaticAssetsAreRevalidated(): void
    {
        $this->assertSame(1, preg_match('/map \$request_uri \$pms_asset_cache \{(.*?)\}/s', $this->config('pms-http.conf'), $map));
        $this->assertMatchesRegularExpression('#^\s*"~\^/assets/v\[0-9\]\+/"\s+"public, max-age=31536000, immutable";$#m', $map[1]);
        $this->assertMatchesRegularExpression('#^\s*"~\^/assets/"\s+"no-cache";$#m', $map[1]);
        // The versioned line must come first: Nginx takes the first matching expression.
        $this->assertLessThan(strpos($map[1], '"~^/assets/"'), strpos($map[1], '"~^/assets/v[0-9]+/"'));
        $this->assertMatchesRegularExpression('/^\s*default\s+"";$/m', $map[1]);
        $this->assertStringContainsString('add_header Cache-Control $pms_asset_cache;', $this->config('pms-headers.conf'));
    }

    /** The version in a script's or stylesheet's path is dropped, and only there. */
    public function testAVersionedAddressServesTheFileItNames(): void
    {
        $this->assertSame(1, preg_match('#^location ~ (\S+) \{\n\s*try_files /assets/\$pms_asset =404;\n\s*include /etc/nginx/pms/pms-gzip\.conf;\n\}#m', $this->config('pms.conf'), $location));
        $pattern = '#' . $location[1] . '#';

        $this->assertSame(1, preg_match($pattern, '/assets/v1766327400/js/player/player.js', $found));
        $this->assertSame('js/player/player.js', $found['pms_asset']);
        $this->assertSame(1, preg_match($pattern, '/assets/v1/css/app.css'));

        foreach (['/assets/vendor/bootstrap-5.3.9/bootstrap.min.css', '/assets/js/app.js', '/assets/v1/icons.svg', '/assets/v1/js/app.php', '/assets/vx/js/app.js'] as $path) {
            $this->assertSame(0, preg_match($pattern, $path), $path);
        }
    }

    /**
     * Scripts and stylesheets are sent compressed, both under their versioned and their plain address.
     * Pages are not: compressing a page that carries a form token invites BREACH.
     */
    public function testStaticFilesAreCompressedAndPagesAreNot(): void
    {
        $server = $this->config('pms.conf');
        preg_match_all('/^location ([^{]*?) \{\n(.*?)^\}/ms', $server, $blocks, PREG_SET_ORDER);
        $compressed = [];

        foreach ($blocks as [, $address, $body]) {
            if (str_contains($body, 'include /etc/nginx/pms/pms-gzip.conf;')) {
                $compressed[] = $address;
            }
        }

        $this->assertCount(2, $compressed);
        $this->assertSame('/assets/', $compressed[1]);
        $this->assertStringStartsWith('~ ^/assets/v[0-9]+/', $compressed[0]);
        // Switched on in those two places only, never for the whole server.
        $this->assertStringNotContainsString('gzip', preg_replace('/^location .*?^\}/ms', '', $server));
        $this->assertMatchesRegularExpression('/^gzip on;$/m', $this->config('pms-gzip.conf'));
        $this->assertMatchesRegularExpression('#^gzip_types [^;]*text/css[^;]*application/javascript#m', $this->config('pms-gzip.conf'));
    }

    public function testNoBlockLosesTheHeaders(): void
    {
        $this->assertStringContainsString('include /etc/nginx/pms/pms-headers.conf;', $this->config('pms.conf'));
        $this->assertStringContainsString('include /etc/nginx/pms/pms-headers.conf;', $this->config('pms-internal.conf'));

        // add_header in a block drops the inherited ones, unless the block includes them again.
        foreach (['pms.conf', 'pms-internal.conf'] as $file) {
            preg_match_all('/^location[^{]*\{(.*?)^\}/ms', $this->config($file), $blocks);

            foreach ($blocks[1] as $block) {
                $this->assertTrue(! str_contains($block, 'add_header') || str_contains($block, 'pms-headers.conf'), $file);
            }
        }
    }

    public function testTheFallbackPolicyAllowsOnlyThisOriginAndNeverDoubles(): void
    {
        $this->assertSame(1, preg_match(
            '/map "\$upstream_http_x_accel_redirect\$upstream_http_content_security_policy" \$pms_fallback_csp \{(.*?)\}/s',
            $this->config('pms-http.conf'),
            $map,
        ));
        // Nothing from PHP (a static file), or a file delivery whose PHP headers Nginx drops.
        $this->assertMatchesRegularExpression('/^\s*""\s+\$pms_static_csp;$/m', $map[1]);
        $this->assertSame(1, preg_match_all('/^\s*"~\^\/"\s+"default-src \'self\';[^"]*frame-ancestors \'none\'[^"]*";$/m', $map[1]));
        $this->assertMatchesRegularExpression('/^\s*default\s+"";$/m', $map[1]);

        $this->assertSame(1, preg_match('/map \$uri \$pms_static_csp \{(.*?)\}/s', $this->config('pms-http.conf'), $static));
        $this->assertSame(2, preg_match_all('/^\s*(?:"[^"]*"|default)\s+"default-src \'self\';[^"]*frame-ancestors \'none\'[^"]*";$/m', $static[1]));
        $this->assertStringNotContainsString('unsafe-eval\'', str_replace("'wasm-unsafe-eval'", '', $static[1]));
    }

    /** WebAssembly only for the styled-subtitle renderer's own files, whose worker needs it. */
    public function testOnlyJassubFilesMayCompileWebAssembly(): void
    {
        $this->assertSame(1, preg_match('/map \$uri \$pms_static_csp \{(.*?)\}/s', $this->config('pms-http.conf'), $static));
        preg_match_all('/^\s*("[^"]*"|default)\s+"([^"]*)";$/m', $static[1], $lines, PREG_SET_ORDER);
        $policies = array_column($lines, 2, 1);

        $this->assertSame(['"~^/assets/vendor/jassub/"', 'default'], array_keys($policies));
        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval';", $policies['"~^/assets/vendor/jassub/"']);
        $this->assertStringNotContainsString('script-src', $policies['default']);
        $this->assertStringContainsString("text/x-ssa                    ass;", $this->config('pms-internal.conf'));
    }

    /**
     * @return iterable<string, array{string, bool}> path, whether PHP builds the policy
     */
    public static function responses(): iterable
    {
        yield 'robots.txt' => ['/robots.txt', false];
        yield 'static script' => ['/assets/js/app.js', false];

        yield 'imported module' => ['/assets/js/player/progress.js', false];
        yield 'versioned module' => ['/assets/v1/js/player/progress.js', false];
        yield 'styled-subtitle worker' => ['/assets/vendor/jassub/dist/worker/worker.js', false];
        yield 'unknown path, handed to PHP' => ['/assets/missing.js', true];
        yield 'refused by Nginx' => ['/missing.php', false];
        yield 'internal location' => ['/_cache/anything', false];
        yield 'PHP response' => ['/ping', true];
    }

    #[DataProvider('responses')]
    public function testRealResponsesCarryEachHeaderOnce(string $path, bool $fromPhp): void
    {
        $base    = rtrim((string) (getenv('PMS_TEST_WEB_URL') ?: 'http://nginx'), '/');
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'follow_location' => 0]]);
        $host    = (string) parse_url($base, PHP_URL_HOST);

        if (gethostbyname($host) === $host && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $this->markTestSkipped("No web server at {$base}.");
        }

        $lines = @get_headers($base . $path, false, $context);

        if ($lines === false) {
            $this->markTestSkipped("No web server at {$base}.");
        }

        $headers = [];

        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value]               = explode(':', $line, 2);
                $headers[strtolower($name)][] = trim($value);
            }
        }

        foreach (self::HEADERS as $name => $value) {
            $this->assertSame([$value], $headers[strtolower($name)] ?? [], "{$name} on {$path}");
        }

        if (str_starts_with($path, '/assets/') && ! $fromPhp) {
            $cache = preg_match('#^/assets/v[0-9]+/#', $path) === 1 ? 'public, max-age=31536000, immutable' : 'no-cache';
            $this->assertSame([$cache], $headers['cache-control'] ?? [], $path);
            $this->assertArrayHasKey('etag', $headers, $path);
        } else {
            $this->assertNotContains('no-cache', $headers['cache-control'] ?? [], $path);
        }

        $policies = $headers['content-security-policy'] ?? [];
        $this->assertCount(1, $policies, "Content-Security-Policy on {$path}");
        $this->assertStringContainsString("frame-ancestors 'none'", $policies[0]);
        // Only PHP's policy needs the blob: worker of the player.
        $this->assertSame($fromPhp, str_contains($policies[0], 'worker-src'), $path);
        $this->assertSame(str_starts_with($path, '/assets/vendor/jassub/'), str_contains($policies[0], "'wasm-unsafe-eval'"), $path);
        // Plain HTTP: browsers would ignore it, so it is not sent.
        $this->assertSame(str_starts_with($base, 'https:'), isset($headers['strict-transport-security']), $path);
    }

    private function config(string $name): string
    {
        return str_replace("\r", '', (string) file_get_contents(ROOTPATH . 'deploy/nginx/' . $name));
    }
}
