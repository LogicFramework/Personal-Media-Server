<?php

declare(strict_types=1);

namespace Modules\Sources\Tests\Support;

use Modules\Sources\Ai\AiHttp;

/**
 * Answers AI calls from a script and keeps what was sent.
 */
final class FakeAiHttp implements AiHttp
{
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<array{status: int, body: string}> */
    public array $answers = [];

    public function post(string $url, array $headers, string $json, int $maxBytes): array
    {
        $this->sent[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode($json, true, 32, JSON_THROW_ON_ERROR)];

        return array_shift($this->answers) ?? ['status' => 500, 'body' => ''];
    }

    /**
     * @param array<string, mixed> $envelope
     */
    public function answer(array $envelope, int $status = 200): void
    {
        $this->answers[] = ['status' => $status, 'body' => json_encode($envelope, JSON_THROW_ON_ERROR)];
    }
}
