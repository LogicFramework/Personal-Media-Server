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

    /** No such list, or one the account may not see: the same answer. */
    public static function listNotFound(): self
    {
        return new self('listNotFound');
    }

    public static function listName(): self
    {
        return new self('listName');
    }

    public static function tooMany(): self
    {
        return new self('tooMany');
    }

    public static function shareWith(): self
    {
        return new self('shareWith');
    }
}
