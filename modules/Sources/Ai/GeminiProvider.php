<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * Gemini generateContent. The key goes in a header, never in the address, so it
 * cannot end up in an access log. JSON output is requested by MIME type; the
 * schema is part of the instructions. **(validate)** with a real key.
 */
final class GeminiProvider extends HttpAiProvider
{
    public const HOST = 'generativelanguage.googleapis.com';

    protected function build(AiRequest $request, string $key): array
    {
        return [
            'https://' . self::HOST . '/v1beta/models/' . rawurlencode($this->model) . ':generateContent',
            ['x-goog-api-key' => $key],
            [
                'systemInstruction' => ['parts' => [['text' => $this->instructions($request)]]],
                'contents'          => [['role' => 'user', 'parts' => [['text' => $request->data]]]],
                'generationConfig'  => ['responseMimeType' => 'application/json', 'maxOutputTokens' => $request->maxOutputTokens],
            ],
        ];
    }

    protected function read(array $envelope): array
    {
        $text = '';

        foreach (is_array($envelope['candidates'][0]['content']['parts'] ?? null) ? $envelope['candidates'][0]['content']['parts'] : [] as $part) {
            $text .= is_array($part) && is_string($part['text'] ?? null) ? $part['text'] : '';
        }

        if ($text === '') {
            throw new AiException(AiException::INVALID_RESPONSE, 'The provider answer has no text.');
        }

        return [$text, self::int($envelope['usageMetadata']['promptTokenCount'] ?? 0), self::int($envelope['usageMetadata']['candidatesTokenCount'] ?? 0)];
    }
}
