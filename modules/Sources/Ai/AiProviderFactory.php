<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

use Closure;

/**
 * Builds the adapter for a stored provider. Cloud kinds talk to their own fixed
 * host whatever the stored address says; the other kinds use the address the
 * administrator entered.
 */
final class AiProviderFactory
{
    public const KINDS = ['openai', 'anthropic', 'gemini', 'deepseek', 'ollama', 'openai_compatible'];

    /** Kinds that need an address from the administrator. */
    public const NEEDS_ADDRESS = ['ollama', 'openai_compatible'];

    /**
     * @param Closure(string): AiHttp|null $cloud    HTTP client for a cloud host, for tests
     * @param Closure(): AiHttp|null       $endpoint HTTP client for an administrator's endpoint, for tests
     */
    public function __construct(private readonly ?Closure $cloud = null, private readonly ?Closure $endpoint = null)
    {
    }

    /**
     * @param array<string, mixed> $provider a row of ai_providers
     */
    public function make(array $provider, ?string $apiKey): AiProvider
    {
        $kind  = (string) ($provider['kind'] ?? '');
        $model = (string) ($provider['model'] ?? '');
        $base  = (string) ($provider['base_url'] ?? '');

        if ($model === '' || ! in_array($kind, self::KINDS, true) || (in_array($kind, self::NEEDS_ADDRESS, true) && $base === '')) {
            throw new AiException(AiException::NOT_CONFIGURED, 'The provider is not complete.');
        }

        return match ($kind) {
            'openai'            => new OpenAiCompatibleProvider($this->cloud('api.openai.com'), $model, 'https://api.openai.com/v1', $apiKey, true),
            'deepseek'          => new OpenAiCompatibleProvider($this->cloud('api.deepseek.com'), $model, 'https://api.deepseek.com', $apiKey, false),
            'anthropic'         => new AnthropicProvider($this->cloud(AnthropicProvider::HOST), $model, '', $apiKey),
            'gemini'            => new GeminiProvider($this->cloud(GeminiProvider::HOST), $model, '', $apiKey),
            'ollama'            => new OllamaProvider($this->endpoint(), $model, $base, null),
            default             => new OpenAiCompatibleProvider($this->endpoint(), $model, $base, $apiKey, false, $apiKey !== null && $apiKey !== ''),
        };
    }

    private function cloud(string $host): AiHttp
    {
        return $this->cloud !== null ? ($this->cloud)($host) : CurlAiHttp::cloud($host);
    }

    private function endpoint(): AiHttp
    {
        return $this->endpoint !== null ? ($this->endpoint)() : CurlAiHttp::endpoint();
    }
}
