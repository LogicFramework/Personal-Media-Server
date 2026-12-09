<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

final class DiscoveryResult
{
    /**
     * @param list<ExternalItem> $items
     */
    public function __construct(
        public readonly ?string $method,
        public readonly array $items,
        /** @var array<string, string> show page => title, when the method read show pages */
        public readonly array $titles = [],
    ) {
    }

    public function found(): bool
    {
        return $this->method !== null;
    }
}
