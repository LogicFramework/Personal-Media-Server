<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use RuntimeException;

/**
 * A refusal: "notFound" for a title the account may not see or that does not
 * exist, "notListable" for one that favorites and watchlist do not hold.
 */
final class ActivityException extends RuntimeException
{
    private function __construct(public readonly string $errorCode)
    {
        parent::__construct(lang('Activity.error.' . $errorCode));
    }

    public static function titleNotFound(): self
    {
        return new self('notFound');
    }

    public static function notListable(): self
    {
        return new self('notListable');
    }
}
