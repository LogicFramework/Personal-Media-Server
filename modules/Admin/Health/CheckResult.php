<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

/**
 * One finding. Both texts are ready to show to an administrator and must not
 * contain secrets.
 */
final readonly class CheckResult
{
    public function __construct(
        public Status $status,
        public string $name,
        public string $detail,
    ) {
    }

    public static function ok(string $name, string $detail): self
    {
        return new self(Status::Ok, $name, $detail);
    }

    public static function warning(string $name, string $detail): self
    {
        return new self(Status::Warning, $name, $detail);
    }

    public static function failed(string $name, string $detail): self
    {
        return new self(Status::Failed, $name, $detail);
    }

    public static function skipped(string $name, string $detail): self
    {
        return new self(Status::Skipped, $name, $detail);
    }
}
