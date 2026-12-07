<?php

declare(strict_types=1);

namespace Modules\Subtitles\Services;

use RuntimeException;

/**
 * A refused request. The code is stable (docs/API.md); the message is translated and safe to show.
 */
final class SubtitleSearchException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $status = 422)
    {
        parent::__construct(lang('Subtitles.error.' . $errorCode));
    }
}
