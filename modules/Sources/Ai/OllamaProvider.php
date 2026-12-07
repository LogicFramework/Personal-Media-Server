<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * A local Ollama server through its chat endpoint, with the schema as the `format`.
 * No key; the address is the administrator's. Speed on this hardware is doubtful
 * **(validate)**.
 */
final class OllamaProvider extends HttpAiProvider
{
    protected function needsKey(): bool
    {
        return false;
    }

    protected function build(AiRequest $request, string $key): array
    {
        return [
            rtrim($this->baseUrl, '/') . '/api/chat',
            [],
            [
                'model'    => $this->model,
                'stream'   => false,
                'format'   => $request->schema,
                'messages' => [
                    ['role' => 'system', 'content' => $request->system],
                    ['role' => 'user', 'content' => $request->data],
                ],
                'options'  => ['num_predict' => $request->maxOutputTokens, 'temperature' => 0],
            ],
        ];
    }

    protected function read(array $envelope): array
    {
        $text = $envelope['message']['content'] ?? null;

        if (! is_string($text)) {
            throw new AiException(AiException::INVALID_RESPONSE, 'The provider answer has no text.');
        }

        return [$text, self::int($envelope['prompt_eval_count'] ?? 0), self::int($envelope['eval_count'] ?? 0)];
    }
}
