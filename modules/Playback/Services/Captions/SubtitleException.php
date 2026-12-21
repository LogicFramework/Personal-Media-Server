<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Captions;

use RuntimeException;

/** A subtitle could not be converted. The message is meant for an operator. */
final class SubtitleException extends RuntimeException
{
}
