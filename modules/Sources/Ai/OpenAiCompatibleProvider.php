<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * Chat completions in the format OpenAI introduced: OpenAI itself, DeepSeek and any
 * compatible service the administrator points it at, local ones included.
 * OpenAI gets the schema as a response format; the others get `json_object` and
 * the schema in the instructions. **(validate)** with real keys.
 */
final class OpenAiCompatibleProvider extends HttpAiProvider
{
    public function __construct(AiHttp $http, string $model, string $baseUrl, ?string $apiKey, private readonly bool $schemaFormat, private readonly bool $keyRequired = true)
    {
        parent::__construct($http, $model, $baseUrl, $apiKey);
    }

    protected function needsKey(): bool
    {
        return $this->keyRequired;
    }

    protected function build(AiRequest $request, string $key): array
    {
        $body = [
            'model'      => $this->model,
            'messages'   => [
                ['role' => 'system', 'content' => $this->schemaFormat ? $request->system : $this->instructions($request)],
                ['role' => 'user', 'content' => $request->data],
            ],
            'max_tokens' => $request->maxOutputTokens,
            'response_format' => $this->schemaFormat
                ? ['type' => 'json_schema', 'json_schema' => ['name' => 'answer', 'strict' => false, 'schema' => $request->schema]]
                : ['type' => 'json_object'],
        ];

        return [rtrim($this->baseUrl, '/') . '/chat/completions', $key === '' ? [] : ['Authorization' => 'Bearer ' . $key], $body];
    }

    protected function read(array $envelope): array
    {
        $text = $envelope['choices'][0]['message']['content'] ?? null;

        if (! is_string($text)) {
            throw new AiException(AiException::INVALID_RESPONSE, 'The provider answer has no text.');
        }

        return [$text, self::int($envelope['usage']['prompt_tokens'] ?? 0), self::int($envelope['usage']['completion_tokens'] ?? 0)];
    }
}
