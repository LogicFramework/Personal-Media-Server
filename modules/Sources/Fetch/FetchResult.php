<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

final class FetchResult
{
    /**
     * @param array<string, string> $headers lower-case names
     */
    public function __construct(
        public readonly string $url,
        public readonly int $status,
        public readonly string $contentType,
        public readonly string $body,
        public readonly array $headers,
        public readonly ?string $etag,
        public readonly ?string $lastModified,
    ) {
    }

    /** The page is what the caller already holds (a conditional request). */
    public function notModified(): bool
    {
        return $this->status === 304;
    }
}
