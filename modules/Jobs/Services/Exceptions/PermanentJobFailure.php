<?php

declare(strict_types=1);

namespace Modules\Jobs\Services\Exceptions;

use RuntimeException;

/**
 * Thrown by a handler when running the job again cannot help.
 */
final class PermanentJobFailure extends RuntimeException
{
}
