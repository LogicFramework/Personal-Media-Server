<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\FetchRules;

/**
 * What an adapter needs to know about one source.
 */
final class SourceEndpoint
{
    /**
     * @param list<string>                $feedUrls  feed addresses the administrator configured
     * @param array<string, list<string>> $rulePages page type => addresses of the pages the extraction rules are applied to
     */
    public function __construct(
        public readonly string $baseUrl,
        public readonly FetchRules $rules,
        public readonly array $feedUrls = [],
        public readonly ?string $apiAdapter = null,
        public readonly ?int $sourceId = null,
        public readonly array $rulePages = [],
    ) {
    }

    /** An address on the source's own origin. */
    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }
}
