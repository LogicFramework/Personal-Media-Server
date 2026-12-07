<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

final class AiResponse
{
    /**
     * @param array<string, mixed> $json the answer, decoded; still untrusted until validated
     */
    public function __construct(
        public readonly array $json,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
    ) {
    }
}
