<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * A request a module refuses, with a stable code and a translated message. Every module's
 * refusals extend it, so a controller turns any of them into a page message or a problem
 * document (Problem) without knowing which module refused.
 */
abstract class Refusal extends RuntimeException
{
    /**
     * @param array<string, string> $errors messages keyed by field name
     * @param array<string, mixed>  $extra  further members of the problem document
     */
    protected function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message,
        public readonly array $errors = [],
        public readonly int $retryAfter = 0,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
