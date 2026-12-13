<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\TestResponse;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Content Security Policy of the responses PHP builds, and noindex in the pages (NFR-07).
 * The headers Nginx adds are covered by WebServerHeadersTest.
 *
 * @internal
 */
final class SecurityHeadersTest extends IdentityTestCase
{
    private const POLICY = [
        'base-uri'        => "'none'",
        'connect-src'     => "'self'",
        'default-src'     => "'self'",
        'form-action'     => "'self'",
        'frame-ancestors' => "'none'",
        'img-src'         => "'self' data:",
        'media-src'       => "'self' blob:",
        'object-src'      => "'none'",
        'script-src'      => "'self'",
        'style-src'       => "'self'",
        'worker-src'      => "'self' blob:",
    ];

    public function testAnonymousResponsesCarryThePolicy(): void
    {
        $this->assertPolicy($this->visit('login'));
        $this->assertPolicy($this->visit('login/password'));
        $this->assertPolicy($this->visit('invite/unknown-token'));
        $this->assertPolicy($this->visit('/'));
        $this->assertPolicy($this->visit('api/v1/me'));
        $this->assertPolicy($this->visit('stream/unknown/file'));
    }

    public function testSignedInPagesCarryThePolicyAndAskNotToBeIndexed(): void
    {
        $account = $this->createAccount('member');
        $this->createProfile($account, 'Maya');
        $this->actingAs($account);

        foreach (['/', 'account', 'pair', 'app-signin'] as $path) {
            $response = $this->visit($path);

            $response->assertStatus(200);
            $this->assertPolicy($response);
            $this->assertStringContainsString(
                '<meta name="robots" content="noindex, nofollow, noarchive">',
                (string) $response->response()->getBody(),
                $path,
            );
        }
    }

    public function testViewsHaveNothingThePolicyWouldBlock(): void
    {
        $views = [
            ...glob(APPPATH . 'Views/{,*/,errors/html/}*.php', GLOB_BRACE),
            ...glob(ROOTPATH . 'modules/*/Views/{,*/}*.php', GLOB_BRACE),
        ];
        $this->assertGreaterThan(8, count($views));

        foreach ($views as $view) {
            // CodeIgniter's own debug page, never shown in production.
            if (basename($view) === 'error_exception.php') {
                continue;
            }

            // The reCAPTCHA script, shown only when a captcha is configured: LoginController adds
            // exactly its two hosts to that one response's policy.
            if (basename($view) === '_captcha.php') {
                continue;
            }

            $source = (string) preg_replace('/<\?(?:php|=).*?(?:\?>|$)/s', '', (string) file_get_contents($view));

            $this->assertDoesNotMatchRegularExpression(
                '/<style\b|<script\b(?![^>]*\bsrc=)|<[^>]*\s(?:style|on[a-z]+)\s*=|javascript:|(?:src|href|action)="(?:https?:)?\/\//i',
                $source,
                $view,
            );
        }
    }

    public function testErrorPagesAskNotToBeIndexed(): void
    {
        foreach (['error_400', 'error_404', 'production'] as $name) {
            $this->assertStringContainsString(
                '<meta name="robots" content="noindex, nofollow, noarchive">',
                (string) file_get_contents(APPPATH . "Views/errors/html/{$name}.php"),
                $name,
            );
        }
    }

    public function testCrawlersAreToldToStayAway(): void
    {
        $this->assertSame("User-agent: *\nDisallow: /", trim(str_replace("\r", '', (string) file_get_contents(PUBLICPATH . 'robots.txt'))));
    }

    private function assertPolicy(TestResponse $result): void
    {
        $response = $result->response();
        // Feature tests stop short of send(), which is where the header is built.
        $response->getCSP()->finalize($response);

        // With debugging on, CodeIgniter adds nonces for its own debug tools.
        $header = (string) preg_replace("/ 'nonce-[^']+'/", '', $response->getHeaderLine('Content-Security-Policy'));
        $policy = [];

        foreach (explode(';', $header) as $directive) {
            [$name, $sources] = explode(' ', trim($directive), 2) + [1 => ''];
            $policy[$name]    = $sources;
        }

        ksort($policy);
        $this->assertSame(self::POLICY, $policy);
        $this->assertFalse($response->hasHeader('Content-Security-Policy-Report-Only'));
    }
}
