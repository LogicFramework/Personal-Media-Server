<?php

declare(strict_types=1);

namespace Modules\Metadata\Exceptions;

/**
 * The provider is rate limiting. Reschedule the work.
 */
final class RateLimitedException extends MetadataException
{
    public function __construct(public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct('TMDB rate limit reached.');
    }
}
