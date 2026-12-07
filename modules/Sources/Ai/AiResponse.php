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
        /** The id of the record of this request, set by the gate. */
        public readonly ?int $requestId = null,
    ) {
    }

    public function withRequestId(int $id): self
    {
        return new self($this->json, $this->inputTokens, $this->outputTokens, $id);
    }
}
