<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

use Closure;

/**
 * The only code of the Sources module that requests anything from a source
 * (EXTERNAL-SOURCES §3, §4). Every request, redirects and robots.txt included:
 *
 *  - is on the source's host list, http or https on an allowed port, without credentials;
 *  - goes to an address validated from one lookup, and only if every address of the name is public;
 *  - respects robots.txt and Crawl-delay, a minimum delay, a daily cap and a back-off;
 *  - stops at 401, 403, 451 and challenge pages and leaves the host blocked until an administrator reviews it;
 *  - is size limited (after decompression) and accepted only with an expected content type.
 *
 * It never retries. A request that must wait throws with the seconds to wait, and
 * the job that asked is rescheduled; only a short pacing wait (up to 30 seconds)
 * is spent in place, and only where the caller gave a waiter, as the CLI jobs do. A host is requested by
 * one job at a time (the source's job is the unit of work).
 */
final class Fetcher
{
    private const REDIRECTS = [301, 302, 303, 307, 308];

    /** Interstitial pages of bot protection, recognised in any answer. */
    private const CHALLENGES = ['cf-chl-', 'challenge-platform', 'Attention Required! | Cloudflare', '<title>Just a moment...</title>'];

    /** Also a challenge when the answer is a refusal; a CAPTCHA widget on a normal page is not. */
    private const CAPTCHAS = ['g-recaptcha', 'h-captcha', 'cf-turnstile'];

    private const ROBOTS_FRESH = 86_400;

    private const MAX_PACING_WAIT = 30;

    /**
     * @param Closure(): bool $enabled whether the module is switched on
     * @param Closure(): int  $clock   seconds since the epoch
     */
    public function __construct(
        private readonly UrlPolicy $policy,
        private readonly Resolver $resolver,
        private readonly AddressGuard $guard,
        private readonly Transport $transport,
        private readonly HostLedger $ledger,
        private readonly string $agentToken,
        private readonly Closure $enabled,
        private readonly Closure $clock,
        /** @var (Closure(int): void)|null */
        private readonly ?Closure $wait = null,
    ) {
    }

    /**
     * @param array<string, string> $conditional `etag` and/or `lastModified` of the copy the caller holds
     *
     * @throws FetchException
     */
    public function get(string $url, FetchRules $rules, array $conditional = [], ?string $sink = null): FetchResult
    {
        if (! ($this->enabled)()) {
            throw new FetchException(FetchException::FAILED, 'The Sources module is switched off.');
        }

        $headers = ['Accept' => implode(', ', $rules->contentTypes)];

        if (isset($conditional['etag'])) {
            $headers['If-None-Match'] = $conditional['etag'];
        }

        if (isset($conditional['lastModified'])) {
            $headers['If-Modified-Since'] = $conditional['lastModified'];
        }

        $target = $this->policy->check($url, $rules->allowedHosts, $rules->extraPorts);

        for ($hop = 0;; $hop++) {
            $robots = $this->robotsOf($target, $rules);

            if (! $robots->allows($target->pathOnly())) {
                throw new FetchException(FetchException::ROBOTS, 'robots.txt does not allow this path.');
            }

            // A redirect is part of the request that led to it, so only the first hop waits.
            $response = $this->exchange($target, $rules, $headers, $rules->maxBytes, $sink, $hop === 0 ? max($rules->minDelaySeconds, $robots->crawlDelay) : 0);

            if (! in_array($response->status, self::REDIRECTS, true)) {
                break;
            }

            $target = $this->redirectTarget($target, $response, $rules, $hop);
        }

        if ($response->status === 304) {
            return new FetchResult($target->url(), 304, '', '', $response->headers, $conditional['etag'] ?? null, $conditional['lastModified'] ?? null);
        }

        $type = strtolower(trim(explode(';', $response->headers['content-type'] ?? '', 2)[0]));

        if ($response->status < 200 || $response->status >= 300) {
            throw new FetchException(FetchException::FAILED, "The host answered HTTP {$response->status}.");
        }

        if (! in_array($type, $rules->contentTypes, true)) {
            throw new FetchException(FetchException::BAD_CONTENT, 'The content type is not one that is expected.');
        }

        return new FetchResult($target->url(), $response->status, $type, $response->body, $response->headers, $response->headers['etag'] ?? null, $response->headers['last-modified'] ?? null);
    }

    /**
     * Fetches one file into a new file at `$sink`, under every rule of get(): the host list, the
     * address checks, robots.txt, pacing, the cap and the byte limit of `$rules` (the limit of
     * the file, not of a page). `$rules->contentTypes` says which media types may be saved.
     *
     * @throws FetchException
     */
    public function download(string $url, FetchRules $rules, string $sink): FetchResult
    {
        return $this->get($url, $rules, [], $sink);
    }

    /** The host's robots.txt, read at most once a day. A file that is absent allows everything. */
    private function robotsOf(Target $page, FetchRules $rules): Robots
    {
        $cached = $this->ledger->robots($page->host);
        $now    = ($this->clock)();

        if ($cached !== null && $cached['fetchedAt'] + self::ROBOTS_FRESH > $now) {
            return Robots::parse($cached['text'], $this->agentToken);
        }

        $target = new Target($page->scheme, $page->host, $page->port, '/robots.txt');
        $hops   = 0;

        do {
            $response = $this->exchange($target, $rules, ['Accept' => 'text/plain'], 524_288, null, null);

            if (! in_array($response->status, self::REDIRECTS, true)) {
                break;
            }

            $target = $this->redirectTarget($target, $response, $rules, $hops++);
        } while (true);

        if ($response->status >= 500) {
            $this->ledger->backOffUntil($page->host, $now + 3600);

            throw new FetchException(FetchException::BACKOFF, 'robots.txt is not available right now.', 3600);
        }

        // Only a file that was read counts; any other answer (404, 410) means there are no rules.
        $text = $response->status >= 200 && $response->status < 300 ? substr($response->body, 0, 524_288) : '';

        $this->ledger->storeRobots($page->host, $text, $now);

        return Robots::parse($text, $this->agentToken);
    }

    /**
     * The next address of a redirect, revalidated like any other.
     *
     * @throws FetchException
     */
    private function redirectTarget(Target $from, TransportResponse $response, FetchRules $rules, int $hop): Target
    {
        $location = $response->headers['location'] ?? '';

        if ($location === '' || $hop >= $rules->maxRedirects) {
            throw new FetchException(FetchException::REDIRECT_REFUSED, 'The redirect is missing or there are too many.');
        }

        try {
            return $this->policy->check($this->absolute($from, $location), $rules->allowedHosts, $rules->extraPorts);
        } catch (FetchException $e) {
            throw new FetchException(FetchException::REDIRECT_REFUSED, 'A redirect leads outside the source: ' . $e->getMessage());
        }
    }

    /**
     * One request: waiting rules, address validation, then the status rules.
     *
     * @param array<string, string> $headers
     * @param int|null              $delay   the minimum delay since the last request, null for robots.txt (never paced)
     */
    private function exchange(Target $target, FetchRules $rules, array $headers, int $maxBytes, ?string $sink, ?int $delay): TransportResponse
    {
        $host = $target->host;
        $now  = ($this->clock)();

        if (($reason = $this->ledger->blockedReason($host)) !== null) {
            throw new FetchException(FetchException::BLOCKED, "The host is blocked until an administrator reviews it ({$reason}).");
        }

        if ($this->ledger->notBefore($host) > $now) {
            throw new FetchException(FetchException::BACKOFF, 'The host asked for time.', $this->ledger->notBefore($host) - $now);
        }

        if ($delay !== null && ($wait = $this->ledger->lastRequestAt($host) + $delay - $now) > 0) {
            if ($this->wait === null || $wait > self::MAX_PACING_WAIT) {
                throw new FetchException(FetchException::THROTTLED, 'Too soon after the last request to the host.', $wait);
            }

            ($this->wait)($wait);
            $now = ($this->clock)();
        }

        if ($this->ledger->requestsOnDay($host, gmdate('Y-m-d', $now)) >= $rules->dailyCap) {
            throw new FetchException(FetchException::CAP_REACHED, 'The daily request cap of the host is reached.', 86_400 - ($now % 86_400));
        }

        $ip = $this->validatedAddress($host);

        $this->ledger->recordRequest($host, $now, $delay !== null);

        return $this->checked($host, $this->transport->get($target, $ip, $headers, $maxBytes, $sink), $now);
    }

    private function validatedAddress(string $host): string
    {
        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new FetchException(FetchException::UNREACHABLE, 'The host name is unknown.', 600);
        }

        // One private address among the answers is enough to refuse the name.
        foreach ($addresses as $address) {
            if (! $this->guard->isPublic($address)) {
                throw new FetchException(FetchException::ADDRESS_REFUSED, 'The host name points to an address that is not public.');
            }
        }

        return $addresses[0];
    }

    private function checked(string $host, TransportResponse $response, int $now): TransportResponse
    {
        $status = $response->status;

        if ($status === 429 || $status === 503) {
            if ($this->looksLikeChallenge($response)) {
                $this->ledger->block($host, "challenge page, HTTP {$status}");

                throw new FetchException(FetchException::BLOCKED, 'The host shows a challenge page.');
            }

            $wait = $this->retryAfter($response->headers['retry-after'] ?? '', $now);
            $this->ledger->backOffUntil($host, $now + $wait);

            throw new FetchException(FetchException::BACKOFF, "The host asked for time (HTTP {$status}).", $wait);
        }

        if (in_array($status, [401, 403, 451], true) || $this->looksLikeChallenge($response)) {
            $this->ledger->block($host, "HTTP {$status}");

            throw new FetchException(FetchException::BLOCKED, "The host refuses access (HTTP {$status}).");
        }

        return $response;
    }

    private function looksLikeChallenge(TransportResponse $response): bool
    {
        if (strtolower($response->headers['cf-mitigated'] ?? '') === 'challenge') {
            return true;
        }

        $head    = substr($response->body, 0, 65_536);
        $markers = $response->status >= 400 ? [...self::CHALLENGES, ...self::CAPTCHAS] : self::CHALLENGES;

        foreach ($markers as $marker) {
            if (str_contains($head, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** Seconds from "Retry-After": a number or an HTTP date, kept between a minute and a day. */
    private function retryAfter(string $value, int $now): int
    {
        $seconds = ctype_digit($value) ? (int) $value : ((($time = strtotime($value)) !== false) ? $time - $now : 300);

        return max(60, min(86_400, $seconds));
    }

    private function absolute(Target $from, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return $from->scheme . ':' . $location;
        }

        $base = $from->scheme . '://' . $from->host . ($from->port === ($from->scheme === 'https' ? 443 : 80) ? '' : ':' . $from->port);

        if (str_starts_with($location, '/')) {
            return $base . $location;
        }

        return $base . rtrim(dirname($from->pathOnly()), '/') . '/' . $location;
    }
}
