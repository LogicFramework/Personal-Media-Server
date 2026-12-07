<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * The Messages API. No tools are offered; the schema is part of the instructions
 * and the answer is validated by the module. **(validate)** with a real key.
 */
final class AnthropicProvider extends HttpAiProvider
{
    public const HOST = 'api.anthropic.com';

    protected function build(AiRequest $request, string $key): array
    {
        return [
            'https://' . self::HOST . '/v1/messages',
            ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'],
            [
                'model'      => $this->model,
                'max_tokens' => $request->maxOutputTokens,
                'system'     => $this->instructions($request),
                'messages'   => [['role' => 'user', 'content' => $request->data]],
            ],
        ];
    }

    protected function read(array $envelope): array
    {
        $text = '';

        foreach (is_array($envelope['content'] ?? null) ? $envelope['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        if ($text === '') {
            throw new AiException(AiException::INVALID_RESPONSE, 'The provider answer has no text.');
        }

        return [$text, self::int($envelope['usage']['input_tokens'] ?? 0), self::int($envelope['usage']['output_tokens'] ?? 0)];
    }
}
