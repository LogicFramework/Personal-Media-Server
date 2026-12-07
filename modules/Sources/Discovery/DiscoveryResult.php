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
    ) {
    }

    public function found(): bool
    {
        return $this->method !== null;
    }
}
