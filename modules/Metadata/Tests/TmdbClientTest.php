<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests;

use CodeIgniter\I18n\Time;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class TmdbClientTest extends MetadataTestCase
{
    public function testSendsTheTokenOnlyAsABearerHeader(): void
    {
        $this->transport->respond(['id' => 11]);

        $this->assertSame(['id' => 11], $this->client()->get('movie/11', ['language' => 'en-US']));
        $this->assertSame('https://api.themoviedb.org/3/movie/11?language=en-US', $this->transport->url());
        $this->assertContains('Authorization: Bearer ' . self::TOKEN, $this->transport->sent[0][CURLOPT_HTTPHEADER]);
    }

    public function testAppliesTimeoutsAndNeverFollowsRedirects(): void
    {
        $this->transport->respond(['id' => 11]);
        $this->client()->get('movie/11');

        $options = $this->transport->sent[0];

        $this->assertEquals(5000, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        $this->assertEquals(15000, $options[CURLOPT_TIMEOUT_MS]);
        $this->assertEquals(0, $options[CURLOPT_FOLLOWLOCATION]);
        $this->assertTrue((bool) $options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertFalse($options[CURLOPT_FAILONERROR]);
    }

    public function testMissingTokenFailsWithoutARequest(): void
    {
        $this->config->tmdbToken = '';

        try {
            $this->client()->get('movie/11');
            $this->fail('Expected an exception.');
        } catch (AuthenticationException) {
            $this->assertSame([], $this->transport->sent);
        }
    }

    public function testWaitsAsAskedWhenRateLimited(): void
    {
        $this->transport->respond([], 429, ['Retry-After' => '3'])->respond(['id' => 11]);

        $this->assertSame(['id' => 11], $this->client()->get('movie/11'));
        $this->assertSame([3], $this->waits);
    }

    public function testUnderstandsRetryAfterAsADate(): void
    {
        Time::setTestNow('2026-12-04 10:00:00', 'UTC');
        $this->transport->respond([], 429, ['Retry-After' => 'Fri, 04 Dec 2026 10:00:05 GMT'])->respond(['id' => 11]);

        $this->client()->get('movie/11');

        $this->assertSame([5], $this->waits);
    }

    public function testHandsALongRateLimitBackToTheCaller(): void
    {
        $this->transport->respond([], 429, ['Retry-After' => '120']);

        try {
            $this->client()->get('movie/11');
            $this->fail('Expected an exception.');
        } catch (RateLimitedException $e) {
            $this->assertSame(120, $e->retryAfterSeconds);
            $this->assertSame([], $this->waits);
            $this->assertCount(1, $this->transport->sent);
        }
    }

    public function testGivesUpOnPersistentRateLimitingWithoutRetryAfter(): void
    {
        $this->transport->respond([], 429)->respond([], 429)->respond([], 429);

        try {
            $this->client()->get('movie/11');
            $this->fail('Expected an exception.');
        } catch (RateLimitedException $e) {
            $this->assertNull($e->retryAfterSeconds);
            $this->assertSame([1, 2], $this->waits);
            $this->assertCount(3, $this->transport->sent);
        }
    }

    public function testRecoversFromABriefOutage(): void
    {
        $this->transport->fail()->respond('<html>', 502)->respond(['id' => 11]);

        $this->assertSame(['id' => 11], $this->client()->get('movie/11'));
        $this->assertSame([1, 2], $this->waits);
    }

    #[DataProvider('outages')]
    public function testReportsALastingOutageAsUnavailable(?int $status): void
    {
        for ($i = 0; $i < 3; $i++) {
            $status === null ? $this->transport->fail('6', 'Could not resolve host') : $this->transport->respond('', $status);
        }

        $this->expectException(ProviderUnavailableException::class);

        $this->client()->get('movie/11');
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function outages(): iterable
    {
        yield 'network' => [null];

        foreach ([408, 500, 502, 503, 504] as $status) {
            yield "HTTP {$status}" => [$status];
        }
    }

    /**
     * @param array<string, mixed>|string     $body
     * @param class-string<MetadataException> $expected
     */
    #[DataProvider('rejections')]
    public function testDoesNotRetryPermanentFailures(array|string $body, int $status, string $expected): void
    {
        $this->transport->respond($body, $status);

        try {
            $this->client()->get('movie/11');
            $this->fail('Expected an exception.');
        } catch (MetadataException $e) {
            $this->assertInstanceOf($expected, $e);
            $this->assertCount(1, $this->transport->sent);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, int, class-string<MetadataException>}>
     */
    public static function rejections(): iterable
    {
        $error = static fn (int $code): array => ['success' => false, 'status_code' => $code, 'status_message' => 'No.'];

        yield 'bad token' => [$error(7), 401, AuthenticationException::class];
        yield 'suspended user' => [$error(45), 403, AuthenticationException::class];
        yield 'unknown id' => [$error(34), 404, NotFoundException::class];
        yield 'entry not found with HTTP 200' => [$error(21), 200, NotFoundException::class];
        yield 'other failure with HTTP 200' => [$error(5), 200, InvalidResponseException::class];
        yield 'invalid parameters' => [$error(5), 422, InvalidResponseException::class];
        yield 'redirect' => ['', 302, InvalidResponseException::class];
        yield 'not JSON' => ['<html>captive portal</html>', 200, InvalidResponseException::class];
        yield 'empty object' => ['{}', 200, InvalidResponseException::class];
    }

    public function testNeverPutsTheTokenInLogsOrExceptions(): void
    {
        $this->transport->fail()->respond('', 503)->respond('', 429)
            ->respond(['success' => false, 'status_code' => 7], 401);

        $messages = [];

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->client()->get('search/movie', ['query' => 'Private Title']);
            } catch (MetadataException $e) {
                $messages[] = (string) $e;
                $this->assertNull($e->getPrevious());
            }
        }

        $this->assertCount(2, $messages);
        $this->assertNotEmpty($this->logger->lines);
        $this->assertStringNotContainsString(self::TOKEN, implode("\n", [...$messages, ...$this->logger->lines]));
        $this->assertStringNotContainsString('Private Title', implode("\n", $this->logger->lines));
    }

    public function testDumpingTheClientOrItsConfigHidesTheToken(): void
    {
        $dump = print_r($this->client(), true) . print_r($this->config->__debugInfo(), true);

        $this->assertStringNotContainsString(self::TOKEN, $dump);
        $this->assertStringContainsString('[redacted]', $dump);
    }
}
