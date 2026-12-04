<?php

declare(strict_types=1);

namespace Modules\Library\Subtitles;

use RuntimeException;

/**
 * A folder could not be listed. That is not the same as "there are no subtitles",
 * and must never lead to subtitles being removed (LIB-05).
 */
class SubtitleDiscoveryException extends RuntimeException
{
}
