<?php

declare(strict_types=1);

namespace Modules\Sources\Analysis;

use Modules\Sources\Rules\ValidationReport;

/**
 * What an analysis produced. `ruleSetId` is a candidate (or a rejected record) that
 * waits for an administrator; nothing in an analysis activates anything.
 */
final class AnalysisResult
{
    public const CANDIDATE = 'candidate';
    public const REJECTED  = 'rejected';
    public const INVALID   = 'invalid';

    /**
     * @param list<string> $errors why the model's answer was not accepted as rules
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $ruleSetId,
        public readonly ?ValidationReport $report,
        public readonly array $errors,
        public readonly ?int $requestId,
    ) {
    }
}
