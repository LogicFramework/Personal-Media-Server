<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

use RuntimeException;

/**
 * A refused playback request. The code is stable (docs/API.md); the message is
 * translated and safe to show.
 */
class PlaybackException extends RuntimeException
{
    /**
     * @param array<string, string> $errors Messages keyed by field name
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct(lang('Playback.error.' . $errorCode));
    }

    public static function notFound(): self
    {
        return new self('not_found', 404);
    }

    public static function invalid(string $field): self
    {
        return new self('validation_failed', errors: [$field => lang('Playback.error.field')]);
    }
}
