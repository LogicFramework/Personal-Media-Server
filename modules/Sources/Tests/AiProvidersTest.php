<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\AiRequest;
use Modules\Sources\Ai\CurlAiHttp;
use Modules\Sources\Tests\Support\FakeAiHttp;

/**
 * The adapters on scripted answers (EXT-06, T9.6). Real services are validated
 * with real keys in X3; these tests fix what is sent and how answers are read.
 *
 * @internal
 */
final class AiProvidersTest extends CIUnitTestCase
{
    private const KEY = 'sk-test-SECRET-0123456789';

    private FakeAiHttp $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->http = new FakeAiHttp();
    }

    private function provider(string $kind, ?string $key = self::KEY, string $base = ''): \Modules\Sources\Ai\AiProvider
    {
        $factory = new AiProviderFactory(fn (string $host): FakeAiHttp => $this->http, fn (): FakeAiHttp => $this->http);

        return $factory->make(['kind' => $kind, 'model' => 'm-1', 'base_url' => $base], $key);
    }

    private function request(): AiRequest
    {
        return new AiRequest('Extract items.', '<page>Ember S01E01</page>', ['type' => 'object', 'properties' => ['items' => ['type' => 'array']]], 500);
    }

    public function testOpenAiSendsTheSchemaAsAFormatAndReadsTheUsage(): void
    {
        $this->http->answer(['choices' => [['message' => ['content' => '{"items": [1]}']]], 'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30]]);

        $response = $this->provider('openai')->complete($this->request());

        $this->assertSame([['items' => [1]], 120, 30], [$response->json, $response->inputTokens, $response->outputTokens]);
        $sent = $this->http->sent[0];
        $this->assertSame('https://api.openai.com/v1/chat/completions', $sent['url']);
        $this->assertSame('Bearer ' . self::KEY, $sent['headers']['Authorization']);
        $this->assertSame('json_schema', $sent['body']['response_format']['type']);
        $this->assertSame(500, $sent['body']['max_tokens']);
        $this->assertSame(['system', 'user'], array_column($sent['body']['messages'], 'role'));
        $this->assertArrayNotHasKey('tools', $sent['body']);
    }

    public function testDeepSeekAndCompatibleServicesGetJsonObjectAndTheSchemaInTheInstructions(): void
    {
        $this->http->answer(['choices' => [['message' => ['content' => "```json\n{\"items\": []}\n```"]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 2]]);
        $this->http->answer(['choices' => [['message' => ['content' => 'Here you go: {"items": [2]} done']]], 'usage' => []]);

        $deepseek = $this->provider('deepseek')->complete($this->request());
        $local    = $this->provider('openai_compatible', null, 'http://192.168.1.20:8080/v1/')->complete($this->request());

        $this->assertSame([], $deepseek->json['items']);
        $this->assertSame([2], $local->json['items']);
        $this->assertSame('https://api.deepseek.com/chat/completions', $this->http->sent[0]['url']);
        $this->assertSame('json_object', $this->http->sent[0]['body']['response_format']['type']);
        $this->assertStringContainsString('JSON schema', $this->http->sent[0]['body']['messages'][0]['content']);
        $this->assertSame('http://192.168.1.20:8080/v1/chat/completions', $this->http->sent[1]['url']);
        $this->assertArrayNotHasKey('Authorization', $this->http->sent[1]['headers'], 'a local service without a key gets no header');
    }

    public function testAnthropicUsesTheMessagesApiWithoutTools(): void
    {
        $this->http->answer(['content' => [['type' => 'text', 'text' => '{"items": [3]}']], 'usage' => ['input_tokens' => 200, 'output_tokens' => 40]]);

        $response = $this->provider('anthropic')->complete($this->request());

        $this->assertSame([[3], 200, 40], [$response->json['items'], $response->inputTokens, $response->outputTokens]);
        $sent = $this->http->sent[0];
        $this->assertSame('https://api.anthropic.com/v1/messages', $sent['url']);
        $this->assertSame([self::KEY, '2023-06-01'], [$sent['headers']['x-api-key'], $sent['headers']['anthropic-version']]);
        $this->assertArrayNotHasKey('tools', $sent['body']);
        $this->assertSame('user', $sent['body']['messages'][0]['role']);
    }

    public function testGeminiKeepsTheKeyOutOfTheAddress(): void
    {
        $this->http->answer(['candidates' => [['content' => ['parts' => [['text' => '{"items": [4]}']]]]], 'usageMetadata' => ['promptTokenCount' => 90, 'candidatesTokenCount' => 10]]);

        $response = $this->provider('gemini')->complete($this->request());

        $this->assertSame([[4], 90, 10], [$response->json['items'], $response->inputTokens, $response->outputTokens]);
        $sent = $this->http->sent[0];
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/m-1:generateContent', $sent['url']);
        $this->assertStringNotContainsString(self::KEY, $sent['url']);
        $this->assertSame(self::KEY, $sent['headers']['x-goog-api-key']);
    }

    public function testOllamaNeedsNoKeyAndSendsTheSchemaAsFormat(): void
    {
        $this->http->answer(['message' => ['content' => '{"items": [5]}'], 'prompt_eval_count' => 300, 'eval_count' => 50]);

        $response = $this->provider('ollama', null, 'http://127.0.0.1:11434')->complete($this->request());

        $this->assertSame([[5], 300, 50], [$response->json['items'], $response->inputTokens, $response->outputTokens]);
        $sent = $this->http->sent[0];
        $this->assertSame('http://127.0.0.1:11434/api/chat', $sent['url']);
        $this->assertSame([], $sent['headers']);
        $this->assertFalse($sent['body']['stream']);
        $this->assertSame('object', $sent['body']['format']['type']);
    }

    /**
     * @dataProvider failures
     *
     * @param array{status: int, body: string} $answer
     */
    public function testFailuresHaveAReasonAndNeverCarryTheKeyOrTheAnswer(array $answer, string $reason): void
    {
        $this->http->answers[] = $answer;

        try {
            $this->provider('openai')->complete($this->request());
            $this->fail('No failure.');
        } catch (AiException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringNotContainsString('LEAKED-PROMPT', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array{status: int, body: string}, string}>
     */
    public static function failures(): iterable
    {
        $echo = 'Incorrect API key provided: ' . self::KEY . ' LEAKED-PROMPT';
        yield '401 echoing the key' => [['status' => 401, 'body' => json_encode(['error' => $echo])], AiException::UNAUTHORIZED];
        yield '403' => [['status' => 403, 'body' => $echo], AiException::UNAUTHORIZED];
        yield '429' => [['status' => 429, 'body' => $echo], AiException::RATE_LIMITED];
        yield '500' => [['status' => 500, 'body' => $echo], AiException::UNAVAILABLE];
        yield '404' => [['status' => 404, 'body' => $echo], AiException::UNAVAILABLE];
        yield 'not JSON' => [['status' => 200, 'body' => 'LEAKED-PROMPT ' . self::KEY], AiException::INVALID_RESPONSE];
        yield 'no text' => [['status' => 200, 'body' => '{"choices": []}'], AiException::INVALID_RESPONSE];
        yield 'text without an object' => [['status' => 200, 'body' => '{"choices": [{"message": {"content": "sorry, I cannot"}}]}'], AiException::INVALID_RESPONSE];
        yield 'a list instead of an object' => [['status' => 200, 'body' => '{"choices": [{"message": {"content": "[1, 2]"}}]}'], AiException::INVALID_RESPONSE];
        yield 'broken JSON' => [['status' => 200, 'body' => '{"choices": [{"message": {"content": "{\"items\": [1,"}}]}'], AiException::INVALID_RESPONSE];
    }

    public function testAProviderWithoutItsKeyOrModelIsNotCalled(): void
    {
        foreach ([null, ''] as $key) {
            try {
                $this->provider('openai', $key)->complete($this->request());
                $this->fail('Called without a key.');
            } catch (AiException $e) {
                $this->assertSame(AiException::NOT_CONFIGURED, $e->reason);
            }
        }

        foreach ([['kind' => 'openai', 'model' => ''], ['kind' => 'ollama', 'model' => 'm', 'base_url' => ''], ['kind' => 'unknown', 'model' => 'm']] as $incomplete) {
            try {
                (new AiProviderFactory())->make($incomplete, 'k');
                $this->fail('Built an incomplete provider.');
            } catch (AiException $e) {
                $this->assertSame(AiException::NOT_CONFIGURED, $e->reason);
            }
        }

        $this->assertSame([], $this->http->sent);
    }

    public function testACloudClientOnlyTalksToItsOwnHost(): void
    {
        foreach (['https://evil.test/v1/chat', 'http://api.openai.com/v1', 'https://api.openai.com:8443/v1', 'https://user:pw@api.openai.com/v1', 'ftp://api.openai.com/'] as $url) {
            try {
                CurlAiHttp::cloud('api.openai.com')->post($url, ['Authorization' => 'Bearer x'], '{}', 1000);
                $this->fail("Reached {$url}");
            } catch (AiException $e) {
                $this->assertSame(AiException::NOT_ALLOWED, $e->reason, $url);
            }
        }

        foreach (['file:///etc/passwd', 'gopher://127.0.0.1/', 'http://user:pw@127.0.0.1/'] as $url) {
            try {
                CurlAiHttp::endpoint()->post($url, [], '{}', 1000);
                $this->fail("Reached {$url}");
            } catch (AiException $e) {
                $this->assertSame(AiException::NOT_ALLOWED, $e->reason, $url);
            }
        }
    }
}
