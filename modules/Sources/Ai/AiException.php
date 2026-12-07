<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

use RuntimeException;

/**
 * Why an AI call did not happen or did not deliver. Messages are fixed texts: they
 * never carry an API key, a prompt, a page or the provider's answer.
 */
final class AiException extends RuntimeException
{
    public const NOT_CONFIGURED   = 'not_configured';
    public const NOT_ALLOWED      = 'not_allowed';
    public const LIMIT_REACHED    = 'limit_reached';
    public const TOO_LARGE        = 'too_large';
    public const UNAUTHORIZED     = 'unauthorized';
    public const RATE_LIMITED     = 'rate_limited';
    public const UNAVAILABLE      = 'unavailable';
    public const INVALID_RESPONSE = 'invalid_response';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
