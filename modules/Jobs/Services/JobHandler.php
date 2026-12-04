<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

/**
 * The work behind one job type. Handlers are created without arguments and
 * must be safe to run again: a job can be delivered more than once.
 */
interface JobHandler
{
    /**
     * Returning means success. Throwing PermanentJobFailure fails the job at
     * once; any other exception retries it while attempts remain. Exception
     * messages are stored and logged, so they must not contain secrets.
     *
     * @param array<array-key, mixed> $payload
     */
    public function handle(array $payload, JobContext $context): void;
}
