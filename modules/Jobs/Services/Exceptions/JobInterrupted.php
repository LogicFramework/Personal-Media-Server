<?php

declare(strict_types=1);

namespace Modules\Jobs\Services\Exceptions;

use RuntimeException;

/**
 * The handler stopped early because the worker is shutting down.
 */
final class JobInterrupted extends RuntimeException
{
}
