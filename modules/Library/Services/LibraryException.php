<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use RuntimeException;

/**
 * A refused request about libraries. The message is translated and safe to show.
 */
class LibraryException extends RuntimeException
{
    /** Asked about something that does not exist, or may not be known to exist. */
    private const NOT_FOUND = ['unknownLibrary', 'unknownFolder', 'unknownGrant'];

    private const FORBIDDEN = ['forbidden', 'notGranted'];

    /** Refused because of the state things are in. */
    private const CONFLICT = ['nameTaken', 'overlap', 'scanActive', 'disabled', 'folderHasEntries', 'grantExists'];

    public function __construct(public readonly string $errorCode)
    {
        parent::__construct(lang('Library.error.' . $errorCode));
    }

    /** The stable `code` of a problem document of the API. */
    public function apiCode(): string
    {
        return in_array($this->errorCode, self::NOT_FOUND, true)
            ? 'not_found'
            : strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $this->errorCode));
    }

    /** The HTTP status of the API. */
    public function status(): int
    {
        return match (true) {
            in_array($this->errorCode, self::NOT_FOUND, true) => 404,
            in_array($this->errorCode, self::FORBIDDEN, true) => 403,
            in_array($this->errorCode, self::CONFLICT, true)  => 409,
            default                                           => 422,
        };
    }
}
