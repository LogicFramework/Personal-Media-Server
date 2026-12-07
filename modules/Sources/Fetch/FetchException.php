<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

use RuntimeException;

/**
 * Why the fetcher did not deliver a page. The reason says what the caller may do:
 * retry later (THROTTLED, BACKOFF, CAP_REACHED, UNREACHABLE), wait for an
 * administrator (BLOCKED) or give the address up (all others).
 */
final class FetchException extends RuntimeException
{
    public const URL_REFUSED      = 'url_refused';
    public const ADDRESS_REFUSED  = 'address_refused';
    public const REDIRECT_REFUSED = 'redirect_refused';
    public const ROBOTS           = 'robots';
    public const THROTTLED        = 'throttled';
    public const BACKOFF          = 'backoff';
    public const CAP_REACHED      = 'cap_reached';
    public const BLOCKED          = 'blocked';
    public const TOO_LARGE        = 'too_large';
    public const BAD_CONTENT      = 'bad_content';
    public const UNREACHABLE      = 'unreachable';
    public const FAILED           = 'failed';

    /**
     * @param int $retryAfter seconds until a retry makes sense, 0 when it does not
     */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($message);
    }
}
