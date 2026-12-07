<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use Config\Encryption;
use Config\Services;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiGate;
use Modules\Sources\Ai\AiLimits;
use Modules\Sources\Ai\AiProviderFactory;
use Modules\Sources\Ai\AiRequest;
use Modules\Sources\Ai\KeyVault;
use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;
use Modules\Sources\Repositories\SourceRepository;
use Modules\Sources\Tests\Support\FakeAiHttp;
use Modules\Sources\Tests\Support\SourcesDatabaseTestCase;

/**
 * Keys at rest, limits, budget and the record of use (EXT-06, EXT-07, T9.6).
 *
 * @internal
 */
final class AiGateTest extends SourcesDatabaseTestCase
{
    private const KEY = 'sk-live-SECRET-9876543210';

    private FakeAiHttp $http;
    private AiProviderRepository $providers;
    private AiUsageRepository $usage;
    private SourceRepository $sources;
    private int $source;

    protected function setUp(): void
    {
        parent::setUp();

        $config      = new Encryption();
        $config->key = str_repeat('k', 32);

        $this->http      = new FakeAiHttp();
        $this->providers = new AiProviderRepository($this->db, new KeyVault(Services::encrypter($config, false)));
        $this->usage     = new AiUsageRepository($this->db);
        $this->sources   = new SourceRepository($this->db);
        $this->source    = $this->sourceId();
        $this->sources->allowAi($this->source, true);
    }

    private function gate(?AiLimits $limits = null): AiGate
    {
        return new AiGate(
            $this->providers,
            $this->usage,
            $this->sources,
            new AiProviderFactory(fn (string $host): FakeAiHttp => $this->http, fn (): FakeAiHttp => $this->http),
            $limits ?? new AiLimits(monthlyBudget: 1.0),
        );
    }

    private function provider(float $in = 1.0, float $out = 2.0, bool $enable = true, string $kind = 'openai'): int
    {
        $id = $this->providers->add($kind, 'Test', 'm-1', $kind === 'ollama' ? 'http://127.0.0.1:11434' : null, $kind === 'ollama' ? null : self::KEY, $in, $out);
        $this->providers->setEnabled($id, $enable);

        return $id;
    }

    private function request(string $data = 'page'): AiRequest
    {
        return new AiRequest('Extract.', $data, ['type' => 'object'], 1000);
    }

    private function ok(int $in = 1000, int $out = 500): void
    {
        $this->http->answer(['choices' => [['message' => ['content' => '{"items": []}']]], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]]);
    }

    private function reason(callable $call): string
    {
        try {
            $call();
        } catch (AiException $e) {
            return $e->reason;
        }

        return 'none';
    }

    public function testTheKeyIsEncryptedAtRestAndNeverLeavesTheRepository(): void
    {
        $id = $this->provider();

        $stored = (string) $this->db->table('ai_providers')->where('id', $id)->get()->getRowArray()['api_key_encrypted'];
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::KEY, $stored);
        $this->assertStringNotContainsString('SECRET', $stored);

        foreach ([$this->providers->find($id), $this->providers->all()] as $shown) {
            $this->assertStringNotContainsString('SECRET', (string) json_encode($shown));
            $this->assertStringNotContainsString('SECRET', var_export($shown, true));
        }

        $this->assertTrue((bool) ($this->providers->find($id)['has_key'] === true || $this->providers->find($id)['has_key'] === 't'));
        $this->assertSame(self::KEY, $this->providers->keyFor($id));

        $this->providers->replaceKey($id, null);
        $this->assertNull($this->providers->keyFor($id));
    }

    public function testAKeySealedWithAnotherInstallationKeyCannotBeRead(): void
    {
        $id = $this->provider();

        $other      = new Encryption();
        $other->key = str_repeat('x', 32);
        $foreign    = new AiProviderRepository($this->db, new KeyVault(Services::encrypter($other, false)));

        $this->assertSame(AiException::NOT_CONFIGURED, $this->reason(fn () => $foreign->keyFor($id)));
    }

    public function testInvalidProvidersAreRefused(): void
    {
        foreach ([['nothing', 'L', 'm', null], ['openai', ' ', 'm', null], ['openai', 'L', '', null], ['ollama', 'L', 'm', null], ['ollama', 'L', 'm', 'file:///etc/passwd'], ['openai_compatible', 'L', 'm', 'javascript:x']] as [$kind, $label, $model, $base]) {
            try {
                $this->providers->add($kind, $label, $model, $base, 'k');
                $this->fail("Accepted {$kind}/{$label}/{$model}/{$base}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->providers->all());
    }

    public function testACallIsRecordedWithTokensAndCostAndNothingElse(): void
    {
        $id = $this->provider(1.0, 2.0);
        $this->ok(1000, 500);

        $response = $this->gate()->call($id, $this->source, 'analyse', $this->request('PRIVATE-PAGE-TEXT'));

        $this->assertSame([1000, 500], [$response->inputTokens, $response->outputTokens]);
        $row = $this->usage->recent()[0];
        $this->assertSame(['ok', 'analyse', 1000, 500], [$row['status'], $row['purpose'], (int) $row['input_tokens'], (int) $row['output_tokens']]);
        $this->assertEqualsWithDelta(0.002, (float) $row['estimated_cost'], 1e-9);
        $this->assertStringNotContainsString('PRIVATE-PAGE-TEXT', (string) json_encode($row));
        $this->assertStringNotContainsString('SECRET', (string) json_encode($row));
    }

    public function testASourceThatDoesNotAllowAiIsNeverSentToAProvider(): void
    {
        $id = $this->provider();
        $this->sources->allowAi($this->source, false);

        $this->assertSame(AiException::NOT_ALLOWED, $this->reason(fn () => $this->gate()->call($id, $this->source, 'analyse', $this->request())));
        $this->assertSame(AiException::NOT_ALLOWED, $this->reason(fn () => $this->gate()->call($id, 99999, 'analyse', $this->request())));
        $this->assertSame([], $this->http->sent);
        $this->assertSame([], $this->usage->recent());
    }

    public function testADisabledOrMissingProviderIsNotCalled(): void
    {
        $off = $this->provider(enable: false);

        $this->assertSame(AiException::NOT_CONFIGURED, $this->reason(fn () => $this->gate()->call($off, $this->source, 'analyse', $this->request())));
        $this->assertSame(AiException::NOT_CONFIGURED, $this->reason(fn () => $this->gate()->call(99999, $this->source, 'analyse', $this->request())));
        $this->assertSame([], $this->http->sent);
    }

    public function testTheBudgetStopsCallsAndStartsAtZero(): void
    {
        $id = $this->provider(1.0, 2.0);

        // Zero budget (the default): a priced provider is not called at all.
        $this->assertSame(AiException::LIMIT_REACHED, $this->reason(fn () => $this->gate(new AiLimits())->call($id, $this->source, 'analyse', $this->request())));
        $this->assertSame([], $this->http->sent);

        // A budget that fits one call but not two: 1000 in + 1000 out is 0.003 per call.
        $limits = new AiLimits(monthlyBudget: 0.004, maxOutputTokens: 1000);
        $this->ok(1000, 1000);
        $this->gate($limits)->call($id, $this->source, 'analyse', $this->request(str_repeat('a', 3000)));
        $this->ok(1000, 1000);

        $this->assertSame(AiException::LIMIT_REACHED, $this->reason(fn () => $this->gate($limits)->call($id, $this->source, 'analyse', $this->request(str_repeat('a', 3000)))));
        $this->assertCount(1, $this->http->sent, 'the second call never left');
        $this->assertCount(1, $this->usage->recent());
    }

    public function testAFreeLocalModelRunsWithoutABudgetButNotWithoutLimits(): void
    {
        $id = $this->provider(0, 0, kind: 'ollama');
        $this->http->answer(['message' => ['content' => '{"items": []}'], 'prompt_eval_count' => 500, 'eval_count' => 50]);

        $this->gate(new AiLimits())->call($id, $this->source, 'analyse', $this->request());

        $this->assertSame([0.0, 1], [$this->usage->thisMonth()['cost'], $this->usage->thisMonth()['requests']]);

        $limits = new AiLimits(requestsPerSourcePerDay: 1);
        $this->assertSame(AiException::LIMIT_REACHED, $this->reason(fn () => $this->gate($limits)->call($id, $this->source, 'analyse', $this->request())));
    }

    public function testRequestAndTokenLimitsAndTheSizeOfTheInput(): void
    {
        $id = $this->provider(0, 0, kind: 'ollama');

        $this->assertSame(AiException::TOO_LARGE, $this->reason(fn () => $this->gate(new AiLimits(maxInputTokens: 100))->call($id, $this->source, 'analyse', $this->request(str_repeat('x', 5000)))));

        $this->http->answer(['message' => ['content' => '{"items": []}'], 'prompt_eval_count' => 900, 'eval_count' => 90]);
        $this->gate(new AiLimits())->call($id, $this->source, 'analyse', $this->request());

        $this->assertSame(AiException::LIMIT_REACHED, $this->reason(fn () => $this->gate(new AiLimits(monthlyRequests: 1))->call($id, $this->source, 'analyse', $this->request())));
        $this->assertSame(AiException::LIMIT_REACHED, $this->reason(fn () => $this->gate(new AiLimits(monthlyTokens: 1000, maxOutputTokens: 500))->call($id, $this->source, 'analyse', $this->request())));
        $this->assertCount(1, $this->http->sent);
    }

    public function testAFailedCallIsRecordedWithItsReasonOnlyAndNeverLeaksTheKey(): void
    {
        $id = $this->provider();
        $this->http->answers[] = ['status' => 401, 'body' => 'bad key ' . self::KEY];

        try {
            $this->gate()->call($id, $this->source, 'analyse', $this->request());
            $this->fail('No failure.');
        } catch (AiException $e) {
            $this->assertSame(AiException::UNAUTHORIZED, $e->reason);
            $this->assertStringNotContainsString('SECRET', $e->getMessage() . $e->getTraceAsString());
        }

        $row = $this->usage->recent()[0];
        $this->assertSame(['failed', 'unauthorized', 0], [$row['status'], $row['error'], (int) $row['input_tokens']]);
        $this->assertStringNotContainsString('SECRET', (string) json_encode($row));
    }
}
