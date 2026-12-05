<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

final readonly class PushResult
{
    /**
     * @param bool $created false when an active job with the same de-duplication key already existed
     */
    public function __construct(
        public int $id,
        public bool $created,
    ) {
    }
}
