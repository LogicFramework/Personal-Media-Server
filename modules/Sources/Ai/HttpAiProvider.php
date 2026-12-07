<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * What the adapters of HTTP model services share: status handling, reading the
 * service's envelope and pulling one JSON object out of the text it produced.
 * Errors carry fixed texts only; the answer, the prompt and the key never appear
 * in an exception.
 */
abstract class HttpAiProvider implements AiProvider
{
    private const MAX_ANSWER_BYTES = 4_194_304;

    public function __construct(
        protected readonly AiHttp $http,
        protected readonly string $model,
        protected readonly string $baseUrl,
        private readonly ?string $apiKey,
    ) {
    }

    final public function complete(AiRequest $request): AiResponse
    {
        if ($this->needsKey() && ($this->apiKey === null || $this->apiKey === '')) {
            throw new AiException(AiException::NOT_CONFIGURED, 'The provider has no API key.');
        }

        [$url, $headers, $body] = $this->build($request, (string) $this->apiKey);

        $answer = $this->http->post($url, $headers, json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), self::MAX_ANSWER_BYTES);

        match (true) {
            $answer['status'] === 401, $answer['status'] === 403 => throw new AiException(AiException::UNAUTHORIZED, 'The provider refused the key.'),
            $answer['status'] === 429 => throw new AiException(AiException::RATE_LIMITED, 'The provider limit is reached.'),
            $answer['status'] < 200 || $answer['status'] >= 300 => throw new AiException(AiException::UNAVAILABLE, 'The provider answered HTTP ' . $answer['status'] . '.'),
            default => null,
        };

        $envelope = json_decode($answer['body'], true, 32);

        if (! is_array($envelope)) {
            throw new AiException(AiException::INVALID_RESPONSE, 'The provider answer is not JSON.');
        }

        [$text, $input, $output] = $this->read($envelope);
        $json                    = self::object($text);

        if ($json === null) {
            throw new AiException(AiException::INVALID_RESPONSE, 'The model did not answer with one JSON object.');
        }

        return new AiResponse($json, max(0, $input), max(0, $output));
    }

    protected function needsKey(): bool
    {
        return true;
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: array<string, mixed>} address, headers, body
     */
    abstract protected function build(AiRequest $request, string $key): array;

    /**
     * @param array<string, mixed> $envelope
     *
     * @return array{0: string, 1: int, 2: int} the model's text and the tokens read and written
     */
    abstract protected function read(array $envelope): array;

    /** The instructions plus, for services without a schema parameter, the schema as text. */
    protected function instructions(AiRequest $request): string
    {
        return $request->system . "\n\nAnswer with one JSON object that matches this JSON schema, and nothing else:\n" . json_encode($request->schema, JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(string $text): ?array
    {
        $text  = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)));
        $start = strpos($text, '{');
        $end   = strrpos($text, '}');

        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        $json = json_decode(substr($text, $start, $end - $start + 1), true, 32);

        return is_array($json) && ! array_is_list($json) ? $json : null;
    }

    protected static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
