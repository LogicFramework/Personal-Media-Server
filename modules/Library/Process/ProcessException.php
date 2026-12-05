<?php

declare(strict_types=1);

namespace Modules\Library\Process;

use RuntimeException;

/**
 * The binary itself could not be run. This is a server problem, not a bad media file.
 */
class ProcessException extends RuntimeException
{
}
