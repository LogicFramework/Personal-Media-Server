<?php

declare(strict_types=1);

namespace Modules\Subtitles\Providers;

use RuntimeException;

/**
 * A provider could not be used. The code is stable and stored; the message is
 * for logs and holds no URL, key or answer text.
 */
final class SubtitleProviderException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';
    public const UNAUTHORIZED   = 'unauthorized';
    public const RATE_LIMITED   = 'rate_limited';
    public const UNAVAILABLE    = 'unavailable';
    public const INVALID        = 'invalid_response';
    public const NO_FILE        = 'no_subtitle_file';
    public const UNSUPPORTED    = 'unsupported_language';

    public function __construct(public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message === '' ? $errorCode : $message);
    }
}
