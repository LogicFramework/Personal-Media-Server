<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use RuntimeException;

/**
 * A refused access operation (contract revision 2). The code is stable; the message is translated.
 */
final class AccessException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra further members of the problem document
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly array $extra = [],
        public readonly int $retryAfter = 0,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function make(string $code, int $status, array $extra = [], int $retryAfter = 0): self
    {
        return new self($code, $status, lang('Access.error.' . $code), $extra, $retryAfter);
    }

    /** @param array<string, string> $errors */
    public static function invalid(array $errors): self
    {
        return new self('validation_failed', 422, implode(' ', $errors), errors: $errors);
    }

    public static function tooMany(int $retryAfter): self
    {
        return new self('too_many_attempts', 429, lang('Access.error.too_many_attempts', [$retryAfter]), retryAfter: $retryAfter);
    }
}
