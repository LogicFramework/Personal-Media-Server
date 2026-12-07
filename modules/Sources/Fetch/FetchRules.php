<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * What one source allows the fetcher (EXTERNAL-SOURCES §3, §4).
 */
final class FetchRules
{
    /**
     * @param list<string> $allowedHosts
     * @param list<int>    $extraPorts
     * @param list<string> $contentTypes accepted media types, lower case, without parameters
     */
    public function __construct(
        public readonly array $allowedHosts,
        public readonly array $extraPorts = [],
        public readonly array $contentTypes = ['text/html', 'application/xhtml+xml', 'application/json', 'application/xml', 'text/xml', 'application/rss+xml', 'application/atom+xml'],
        public readonly int $maxBytes = 2_097_152,
        public readonly int $maxRedirects = 3,
        public readonly int $minDelaySeconds = 5,
        public readonly int $dailyCap = 500,
    ) {
    }
}
