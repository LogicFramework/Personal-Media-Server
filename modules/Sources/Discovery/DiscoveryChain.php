<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\Fetcher;

/**
 * Tries the methods in order; the first that yields valid items wins and is
 * returned so it can be pinned to the source. A pinned method is tried first.
 * Whatever stops the fetcher (a block, a back-off, the cap) stops the chain: those
 * are not reasons to try another method, and nothing here asks an AI.
 */
final class DiscoveryChain
{
    public function __construct(
        private readonly AdapterRegistry $adapters,
        private readonly ItemValidator $validator = new ItemValidator(),
    ) {
    }

    /**
     * @throws \Modules\Sources\Fetch\FetchException when the fetcher stops
     */
    public function discover(Fetcher $fetcher, SourceEndpoint $source, ?string $pinned = null): DiscoveryResult
    {
        $chain = $this->adapters->chainFor($source);

        if ($pinned !== null) {
            usort($chain, static fn (SourceAdapter $a, SourceAdapter $b): int => ($b->method() === $pinned) <=> ($a->method() === $pinned));
        }

        foreach ($chain as $adapter) {
            $items = $adapter->discover($fetcher, $source);
            $valid = $items === null ? [] : $this->validator->valid($items, $source->rules);

            if ($valid !== []) {
                return new DiscoveryResult($adapter->method(), $valid, $adapter instanceof PageLinksAdapter ? $adapter->titles() : []);
            }
        }

        return new DiscoveryResult(null, []);
    }
}
