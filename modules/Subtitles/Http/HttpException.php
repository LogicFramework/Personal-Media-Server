<?php

declare(strict_types=1);

namespace Modules\Subtitles\Http;

use RuntimeException;

/**
 * A transfer that did not happen. The message never holds a URL or a header,
 * which can carry the API key.
 */
final class HttpException extends RuntimeException
{
    public const TOO_LARGE   = 'too_large';
    public const FORBIDDEN   = 'forbidden_host';
    public const UNREACHABLE = 'unreachable';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
