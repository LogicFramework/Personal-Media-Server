<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

final readonly class JobOutcome
{
    /**
     * @param JobStatus|null $status the status the job was left in; null when the reservation was lost
     */
    public function __construct(
        public Job $job,
        public ?JobStatus $status,
    ) {
    }
}
