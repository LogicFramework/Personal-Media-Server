<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use RuntimeException;

/**
 * A refused request about libraries. The message is translated and safe to show.
 */
class LibraryException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct(lang('Library.error.' . $errorCode));
    }
}
