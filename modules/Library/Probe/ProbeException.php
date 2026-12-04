<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

use RuntimeException;

/**
 * One media file is corrupt, unreadable or not a video.
 */
class ProbeException extends RuntimeException
{
}
