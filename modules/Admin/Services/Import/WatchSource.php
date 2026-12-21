<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Closure;
use Generator;

/**
 * A server watch history is imported from (ADM-10): Jellyfin, Emby or Plex. Read by the worker only.
 */
interface WatchSource
{
    /**
     * @return list<array{id: string, name: string}>
     *
     * @throws ImportSourceException
     */
    public function users(): array;

    /**
     * The movies and episodes the user played or started, page by page.
     *
     * @param Closure(): void $tick called once per page, to keep the job alive
     *
     * @return Generator<int, SourceItem>
     *
     * @throws ImportSourceException
     */
    public function items(string $userId, Closure $tick): Generator;
}
