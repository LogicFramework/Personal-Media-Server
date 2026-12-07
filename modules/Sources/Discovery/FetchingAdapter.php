<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchResult;
use Modules\Sources\Fetch\Fetcher;

/**
 * What the adapters share: asking the fetcher, and telling "this method does not
 * apply here" (an address that is not there, is disallowed or is the wrong kind of
 * page) from "stop" (blocked, back-off, cap, switched off), which is rethrown.
 */
abstract class FetchingAdapter implements SourceAdapter
{
    private const NOT_APPLICABLE = [
        FetchException::FAILED,
        FetchException::BAD_CONTENT,
        FetchException::TOO_LARGE,
        FetchException::ROBOTS,
        FetchException::URL_REFUSED,
        FetchException::REDIRECT_REFUSED,
    ];

    protected function page(Fetcher $fetcher, SourceEndpoint $source, string $url): ?FetchResult
    {
        try {
            return $fetcher->get($url, $source->rules);
        } catch (FetchException $e) {
            if (in_array($e->reason, self::NOT_APPLICABLE, true)) {
                return null;
            }

            throw $e;
        }
    }

    protected static function date(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 64) {
            return null;
        }

        try {
            return (new \DateTimeImmutable(trim($value)))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    /** An address relative to the page it was found on. */
    protected static function resolve(string $base, string $reference): string
    {
        $reference = trim($reference);

        if (preg_match('#^https?://#i', $reference) === 1) {
            return $reference;
        }

        $parts = parse_url($base);
        $root  = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return match (true) {
            str_starts_with($reference, '//') => ($parts['scheme'] ?? 'https') . ':' . $reference,
            str_starts_with($reference, '/')  => $root . $reference,
            default                           => $root . rtrim(dirname($parts['path'] ?? '/') === '.' ? '' : dirname($parts['path'] ?? '/'), '/') . '/' . $reference,
        };
    }
}
