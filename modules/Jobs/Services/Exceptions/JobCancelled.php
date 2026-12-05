<?php

declare(strict_types=1);

namespace Modules\Jobs\Services\Exceptions;

use RuntimeException;

/**
 * The job was cancelled while running.
 */
final class JobCancelled extends RuntimeException
{
}
