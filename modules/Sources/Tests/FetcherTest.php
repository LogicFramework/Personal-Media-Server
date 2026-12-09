<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Fetch\AddressGuard;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\MemoryHostLedger;
use Modules\Sources\Fetch\UrlPolicy;
use Modules\Sources\Tests\Support\FakeNetwork;

/**
 * The fetcher against the cases of EXTERNAL-SOURCES §3, §4 and X1.
 *
 * @internal
 */
final class FetcherTest extends CIUnitTestCase
{
    private FakeNetwork $net;
    private MemoryHostLedger $ledger;
    private int $now = 1_800_000_000;
    private bool $enabled = true;
    private FetchRules $rules;

    protected function setUp(): void
    {
        parent::setUp();

        $this->net    = new FakeNetwork();
        $this->ledger = new MemoryHostLedger();
        $this->rules  = new FetchRules(['example.org', 'cdn.example.org'], minDelaySeconds: 5, dailyCap: 5);

        $this->net->names['example.org']     = ['93.184.216.34'];
        $this->net->names['cdn.example.org'] = ['93.184.216.35'];
        $this->net->page('example.org/robots.txt', "User-agent: *\nDisallow: /private\n", ['content-type' => 'text/plain']);
        $this->net->page('example.org/shows', '<html>shows</html>', ['content-type' => 'text/html; charset=utf-8', 'etag' => '"v1"', 'last-modified' => 'Mon, 01 Jan 2026 00:00:00 GMT']);
    }

    private function fetcher(): Fetcher
    {
        return new Fetcher(
            new UrlPolicy(),
            $this->net,
            new AddressGuard(),
            $this->net,
            $this->ledger,
            'PersonalMediaServer',
            fn (): bool => $this->enabled,
            fn (): int => $this->now,
        );
    }

    private function reason(callable $action): string
    {
        try {
            $action();
        } catch (FetchException $e) {
            return $e->reason;
        }

        return 'none';
    }

    public function testDeliversAPageAfterReadingRobotsOnce(): void
    {
        $result = $this->fetcher()->get('https://example.org/shows', $this->rules);

        $this->assertSame([200, 'text/html', '<html>shows</html>', '"v1"'], [$result->status, $result->contentType, $result->body, $result->etag]);
        $this->assertSame(['https://example.org/robots.txt', 'https://example.org/shows'], $this->net->urls());

        $this->now += 10;
        $this->fetcher()->get('https://example.org/shows', $this->rules);
        $this->assertCount(3, $this->net->requests, 'robots.txt is read once a day');

        $this->now += 90_000;
        $this->fetcher()->get('https://example.org/shows', $this->rules);
        $this->assertCount(5, $this->net->requests);
    }

    public function testConnectsToTheAddressItValidatedAndLooksTheNameUpOncePerRequest(): void
    {
        $this->fetcher()->get('https://example.org/shows', $this->rules);

        $this->assertSame(['93.184.216.34', '93.184.216.34'], array_column($this->net->requests, 'ip'));
        $this->assertSame(2, $this->net->lookups);
    }

    public function testNothingIsRequestedWhileTheModuleIsSwitchedOff(): void
    {
        $this->enabled = false;

        $this->assertSame(FetchException::FAILED, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
        $this->assertSame(0, $this->net->lookups);
        $this->assertSame([], $this->net->requests);
    }

    /**
     * @dataProvider addresses
     *
     * @param list<string> $answer
     */
    public function testARefusedAddressIsNeverConnectedTo(array $answer): void
    {
        $this->net->names['example.org'] = $answer;

        $this->assertSame(FetchException::ADDRESS_REFUSED, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
        $this->assertSame([], $this->net->requests);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function addresses(): iterable
    {
        yield 'loopback' => [['127.0.0.1']];
        yield 'private' => [['192.168.1.5']];
        yield 'metadata' => [['169.254.169.254']];
        yield 'v6 loopback' => [['::1']];
        yield 'mapped private' => [['::ffff:10.0.0.1']];
        yield 'public and private mixed (rebinding by answer)' => [['93.184.216.34', '10.0.0.1']];
        yield 'private first' => [['10.0.0.1', '93.184.216.34']];
    }

    public function testAnUnknownHostIsUnreachable(): void
    {
        $this->net->names['example.org'] = [];

        $this->assertSame(FetchException::UNREACHABLE, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
    }

    public function testOtherHostsAndSchemesAreRefusedBeforeAnyLookup(): void
    {
        foreach (['https://evil.test/', 'ftp://example.org/', 'http://127.0.0.1/', 'https://example.org:22/'] as $url) {
            $this->assertSame(FetchException::URL_REFUSED, $this->reason(fn () => $this->fetcher()->get($url, $this->rules)), $url);
        }

        $this->assertSame(0, $this->net->lookups);
    }

    public function testRedirectsAreFollowedWithinTheSourceAndRevalidated(): void
    {
        $this->net->redirect('example.org/old', '/shows', 301);
        $this->net->redirect('example.org/hop', 'https://cdn.example.org/page');
        $this->net->page('cdn.example.org/robots.txt', '', ['content-type' => 'text/plain']);
        $this->net->page('cdn.example.org/page', 'cdn', ['content-type' => 'text/html']);

        $this->assertSame('https://example.org/shows', $this->fetcher()->get('https://example.org/old', $this->rules)->url);

        $this->now += 10;
        $this->assertSame('https://cdn.example.org/page', $this->fetcher()->get('https://example.org/hop', $this->rules)->url);
    }

    /**
     * @dataProvider badRedirects
     */
    public function testARedirectOutOfTheSourceIsRefused(string $location): void
    {
        $this->net->redirect('example.org/out', $location);

        $this->assertSame(FetchException::REDIRECT_REFUSED, $this->reason(fn () => $this->fetcher()->get('https://example.org/out', $this->rules)));
        $this->assertSame(['https://example.org/robots.txt', 'https://example.org/out'], $this->net->urls());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badRedirects(): iterable
    {
        yield 'other host' => ['https://evil.test/'];
        yield 'internal address' => ['http://169.254.169.254/latest/meta-data/'];
        yield 'loopback' => ['http://127.0.0.1:8080/'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'scheme relative to another host' => ['//evil.test/x'];
        yield 'credentials' => ['https://user:pw@example.org/'];
        yield 'empty' => [''];
    }

    public function testRedirectLoopsAreCutOff(): void
    {
        $this->net->redirect('example.org/a', '/b');
        $this->net->redirect('example.org/b', '/a');
        $this->rules = new FetchRules(['example.org'], minDelaySeconds: 0, dailyCap: 50);

        $this->assertSame(FetchException::REDIRECT_REFUSED, $this->reason(fn () => $this->fetcher()->get('https://example.org/a', $this->rules)));
        $this->assertCount(5, $this->net->requests, 'robots.txt and the first page plus three redirects');
    }

    public function testARedirectToADifferentHostIsCheckedAgainstTheRobotsOfThatHost(): void
    {
        $this->net->page('cdn.example.org/robots.txt', "User-agent: *\nDisallow: /\n", ['content-type' => 'text/plain']);
        $this->net->redirect('example.org/hop', 'https://cdn.example.org/page');

        $this->assertSame(FetchException::ROBOTS, $this->reason(fn () => $this->fetcher()->get('https://example.org/hop', $this->rules)));
        $this->assertNotContains('https://cdn.example.org/page', $this->net->urls());
    }

    public function testRobotsDisallowedPathsAreNotFetched(): void
    {
        $this->assertSame(FetchException::ROBOTS, $this->reason(fn () => $this->fetcher()->get('https://example.org/private/x', $this->rules)));
        $this->assertSame(['https://example.org/robots.txt'], $this->net->urls());
    }

    public function testAbsentRobotsAllowsAndAnUnavailableOneWaits(): void
    {
        unset($this->net->pages['example.org/robots.txt']);
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);

        $this->net = new FakeNetwork();
        $this->net->names['example.org'] = ['93.184.216.34'];
        $this->ledger                    = new MemoryHostLedger();
        $this->net->page('example.org/robots.txt', 'down', ['content-type' => 'text/plain'], 500);

        $this->assertSame(FetchException::BACKOFF, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
        $this->assertSame(['https://example.org/robots.txt'], $this->net->urls());
    }

    public function testRobotsCrawlDelayRaisesTheMinimumDelay(): void
    {
        $this->net->page('example.org/robots.txt', "User-agent: *\nCrawl-delay: 30\n", ['content-type' => 'text/plain']);

        $this->fetcher()->get('https://example.org/shows', $this->rules);
        $this->now += 20;

        try {
            $this->fetcher()->get('https://example.org/shows', $this->rules);
            $this->fail('Asked again within the crawl delay.');
        } catch (FetchException $e) {
            $this->assertSame(FetchException::THROTTLED, $e->reason);
            $this->assertSame(10, $e->retryAfter);
        }

        $this->now += 10;
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);
    }

    public function testRequestsAreSpacedByTheMinimumDelay(): void
    {
        $this->fetcher()->get('https://example.org/shows', $this->rules);
        $this->now += 2;

        $this->assertSame(FetchException::THROTTLED, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));

        $this->now += 3;
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);
    }

    public function testTheDailyCapStopsRequestsUntilTheNextDay(): void
    {
        // The cap is 5 and robots.txt counts: 1 + 4 pages.
        for ($i = 0; $i < 4; $i++) {
            $this->fetcher()->get('https://example.org/shows', $this->rules);
            $this->now += 6;
        }

        try {
            $this->fetcher()->get('https://example.org/shows', $this->rules);
            $this->fail('The cap was ignored.');
        } catch (FetchException $e) {
            $this->assertSame(FetchException::CAP_REACHED, $e->reason);
            $this->assertGreaterThan(0, $e->retryAfter);
        }

        $this->now += 86_400;
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);
    }

    public function testTooManyRequestsBacksOffForRetryAfter(): void
    {
        $this->net->page('example.org/busy', 'slow down', ['retry-after' => '120'], 429);

        try {
            $this->fetcher()->get('https://example.org/busy', $this->rules);
            $this->fail('Not backed off.');
        } catch (FetchException $e) {
            $this->assertSame([FetchException::BACKOFF, 120], [$e->reason, $e->retryAfter]);
        }

        $before = count($this->net->requests);
        $this->now += 60;
        $this->assertSame(FetchException::BACKOFF, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
        $this->assertCount($before, $this->net->requests, 'nothing is sent during the back-off');

        $this->now += 61;
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);
    }

    public function testServiceUnavailableWithoutRetryAfterBacksOffFiveMinutes(): void
    {
        $this->net->page('example.org/busy', '', [], 503);

        try {
            $this->fetcher()->get('https://example.org/busy', $this->rules);
        } catch (FetchException $e) {
            $this->assertSame([FetchException::BACKOFF, 300], [$e->reason, $e->retryAfter]);
        }
    }

    /**
     * @dataProvider refusals
     *
     * @param array<string, string> $headers
     */
    public function testRefusalsAndChallengesBlockTheHostUntilReviewed(int $status, array $headers, string $body): void
    {
        $this->net->page('example.org/gate', $body, $headers, $status);

        $this->assertSame(FetchException::BLOCKED, $this->reason(fn () => $this->fetcher()->get('https://example.org/gate', $this->rules)));
        $this->assertNotNull($this->ledger->blockedReason('example.org'));

        $before = count($this->net->requests);
        $this->now += 100_000;
        $this->assertSame(FetchException::BLOCKED, $this->reason(fn () => $this->fetcher()->get('https://example.org/shows', $this->rules)));
        $this->assertCount($before, $this->net->requests, 'a blocked host is not asked again');

        $this->ledger->unblock('example.org');
        $this->assertSame(200, $this->fetcher()->get('https://example.org/shows', $this->rules)->status);
    }

    /**
     * @return iterable<string, array{int, array<string, string>, string}>
     */
    public static function refusals(): iterable
    {
        yield '401' => [401, [], ''];
        yield '403' => [403, ['content-type' => 'text/html'], 'Forbidden'];
        yield '451' => [451, [], ''];
        yield 'Cloudflare challenge header' => [200, ['cf-mitigated' => 'challenge', 'content-type' => 'text/html'], 'x'];
        yield 'challenge page' => [200, ['content-type' => 'text/html'], '<html><title>Just a moment...</title><script src="/cdn-cgi/challenge-platform/h/b"></script>'];
        yield 'challenge with 503' => [503, ['content-type' => 'text/html'], '<div class="cf-chl-widget"></div>'];
        yield 'captcha on a refusal' => [403, [], '<div class="g-recaptcha"></div>'];
    }

    public function testACaptchaWidgetOnAnOrdinaryPageIsNotAChallenge(): void
    {
        $this->net->page('example.org/login', '<form><div class="g-recaptcha"></div><div class="cf-turnstile"></div></form>', ['content-type' => 'text/html']);

        $this->assertSame(200, $this->fetcher()->get('https://example.org/login', $this->rules)->status);
        $this->assertNull($this->ledger->blockedReason('example.org'));
    }

    public function testLargeAnswersAndUnexpectedContentAreRefused(): void
    {
        $this->net->page('example.org/big', str_repeat('a', 5000), ['content-type' => 'text/html']);
        $this->net->page('example.org/movie', 'x', ['content-type' => 'video/mp4']);
        $this->net->page('example.org/untyped', 'x', []);
        $this->rules = new FetchRules(['example.org'], maxBytes: 1000, minDelaySeconds: 0, dailyCap: 50);

        $this->assertSame(FetchException::TOO_LARGE, $this->reason(fn () => $this->fetcher()->get('https://example.org/big', $this->rules)));
        $this->assertSame(FetchException::BAD_CONTENT, $this->reason(fn () => $this->fetcher()->get('https://example.org/movie', $this->rules)));
        $this->assertSame(FetchException::BAD_CONTENT, $this->reason(fn () => $this->fetcher()->get('https://example.org/untyped', $this->rules)));
    }

    public function testNotFoundIsAFailureNotABlock(): void
    {
        $this->assertSame(FetchException::FAILED, $this->reason(fn () => $this->fetcher()->get('https://example.org/missing', $this->rules)));
        $this->assertNull($this->ledger->blockedReason('example.org'));
    }

    public function testConditionalRequestsSendValidatorsAndReportNotModified(): void
    {
        $this->net->page('example.org/shows', '', ['etag' => '"v1"'], 304);

        $result = $this->fetcher()->get('https://example.org/shows', $this->rules, ['etag' => '"v1"', 'lastModified' => 'Mon, 01 Jan 2026 00:00:00 GMT']);

        $this->assertTrue($result->notModified());
        $this->assertSame('"v1"', $result->etag);
        $sent = $this->net->requests[1]['headers'];
        $this->assertSame(['"v1"', 'Mon, 01 Jan 2026 00:00:00 GMT'], [$sent['If-None-Match'], $sent['If-Modified-Since']]);
    }
}
