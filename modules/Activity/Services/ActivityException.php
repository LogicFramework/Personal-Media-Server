<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use RuntimeException;

/**
 * A title the account may not see, or that does not exist.
 */
final class ActivityException extends RuntimeException
{
    public static function titleNotFound(): self
    {
        return new self(lang('Activity.error.notFound'));
    }
}
