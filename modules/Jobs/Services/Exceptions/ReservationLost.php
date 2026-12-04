<?php

declare(strict_types=1);

namespace Modules\Jobs\Services\Exceptions;

use RuntimeException;

/**
 * The job was recovered as stale and no longer belongs to this worker.
 */
final class ReservationLost extends RuntimeException
{
}
