<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

use Modules\Sources\Config\Sources;

/**
 * The limits on AI use (EXTERNAL-SOURCES §8, EXT-07). They are the module's
 * settings: the defaults in `Sources`, overridden by what an administrator saved.
 * The budget starts at zero, so nothing that costs money runs until it is set.
 */
final class AiLimits
{
    public function __construct(
        public readonly float $monthlyBudget = 0.0,
        public readonly int $monthlyRequests = 200,
        public readonly int $monthlyTokens = 2_000_000,
        public readonly int $requestsPerSourcePerDay = 10,
        public readonly int $maxInputTokens = 30_000,
        public readonly int $maxOutputTokens = 4_000,
    ) {
    }

    public static function current(): self
    {
        $setting = static fn (string $name): mixed => service('settings')->get(Sources::class . '.' . $name);

        return new self(
            (float) $setting('aiMonthlyBudget'),
            (int) $setting('aiMonthlyRequests'),
            (int) $setting('aiMonthlyTokens'),
            (int) $setting('aiRequestsPerSourcePerDay'),
            (int) $setting('aiMaxInputTokens'),
            (int) $setting('aiMaxOutputTokens'),
        );
    }
}
