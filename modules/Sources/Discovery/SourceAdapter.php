<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\Fetcher;

/**
 * One way of learning what a source published (EXTERNAL-SOURCES §2). Adapters ask
 * the fetcher for pages and nothing else; they never reach the network
 * themselves and never execute what a page contains.
 */
interface SourceAdapter
{
    /** `api`, `wordpress`, `feed` or `structured`: the value stored as the source's method. */
    public function method(): string;

    /**
     * @return list<ExternalItem>|null null when the method does not apply to the source
     *
     * @throws FetchException blocked, back-off, cap and similar: the chain stops there
     */
    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array;
}
