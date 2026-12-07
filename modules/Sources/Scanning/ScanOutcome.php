<?php

declare(strict_types=1);

namespace Modules\Sources\Scanning;

/**
 * How one scan ended. `status` is what the run record says; `regeneration` says what,
 * if anything, was done about a layout change.
 */
final class ScanOutcome
{
    public const OK      = 'ok';
    public const BAD     = 'bad';
    public const ERROR   = 'error';
    public const BLOCKED = 'blocked';
    public const SKIPPED = 'skipped';

    public const REGENERATED_CANDIDATE = 'candidate';
    public const REGENERATED_ACTIVATED = 'activated';
    public const REGENERATION_FAILED   = 'failed';
    public const REGENERATION_WAITING  = 'waiting';

    public function __construct(
        public readonly string $status,
        public readonly int $found = 0,
        public readonly int $added = 0,
        public readonly ?string $regeneration = null,
    ) {
    }
}
