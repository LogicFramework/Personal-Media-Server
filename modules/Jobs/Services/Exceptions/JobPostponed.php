<?php

declare(strict_types=1);

namespace Modules\Jobs\Services\Exceptions;

use RuntimeException;

/**
 * The handler cannot go on now, for example because a service it needs is not
 * answering, and asks to be run again later.
 */
final class JobPostponed extends RuntimeException
{
    public function __construct(public readonly int $delaySeconds)
    {
        parent::__construct('The job was postponed.');
    }
}
