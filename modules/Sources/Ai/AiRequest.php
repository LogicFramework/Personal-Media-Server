<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * What is sent to a model: fixed instructions, the reduced page as delimited data,
 * and the JSON schema the answer must have. No tools, no browsing, no history.
 */
final class AiRequest
{
    /**
     * @param array<string, mixed> $schema JSON schema of the only accepted answer
     */
    public function __construct(
        public readonly string $system,
        public readonly string $data,
        public readonly array $schema,
        public readonly int $maxOutputTokens = 4000,
    ) {
    }

    /** A rough size in tokens, high on purpose (three characters to a token). */
    public function estimatedInputTokens(): int
    {
        return (int) ceil((strlen($this->system) + strlen($this->data) + strlen((string) json_encode($this->schema))) / 3);
    }
}
