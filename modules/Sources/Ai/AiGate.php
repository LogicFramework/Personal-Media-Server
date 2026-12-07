<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

use Modules\Sources\Repositories\AiProviderRepository;
use Modules\Sources\Repositories\AiUsageRepository;
use Modules\Sources\Repositories\SourceRepository;

/**
 * The only way to reach a model. Before a request leaves, the source must allow AI,
 * the provider must be enabled and complete, and the request must fit the limits:
 * input size, requests per source and day, requests and tokens per month, and the
 * monthly budget (a priced provider needs one; a free local model does not).
 * Every request that reaches a provider is recorded with its tokens and estimated
 * cost; a request that was stopped here is not sent and costs nothing.
 */
final class AiGate
{
    private const ONE_MILLION = 1_000_000.0;

    public function __construct(
        private readonly AiProviderRepository $providers,
        private readonly AiUsageRepository $usage,
        private readonly SourceRepository $sources,
        private readonly AiProviderFactory $factory,
        private readonly AiLimits $limits,
    ) {
    }

    /**
     * @throws AiException
     */
    public function call(int $providerId, int $sourceId, string $purpose, AiRequest $request): AiResponse
    {
        $provider = $this->providers->find($providerId);

        if ($provider === null || ! in_array($provider['enabled'], [true, 't', '1', 1], true)) {
            throw new AiException(AiException::NOT_CONFIGURED, 'The provider is missing or switched off.');
        }

        if (! $this->sources->aiAllowed($sourceId)) {
            throw new AiException(AiException::NOT_ALLOWED, 'This source is not allowed to use AI.');
        }

        $input   = $request->estimatedInputTokens();
        $output  = min($request->maxOutputTokens, $this->limits->maxOutputTokens);
        $request = new AiRequest($request->system, $request->data, $request->schema, $output);

        if ($input > $this->limits->maxInputTokens) {
            throw new AiException(AiException::TOO_LARGE, 'The request is larger than allowed.');
        }

        $this->checkLimits($sourceId, $input + $output, $this->cost($provider, $input, $output));

        $adapter = $this->factory->make($provider, $this->providers->keyFor($providerId));

        try {
            $response = $adapter->complete($request);
        } catch (AiException $e) {
            // A failed call may still have been charged; it counts as a request, not as tokens.
            $this->usage->record($providerId, $sourceId, $purpose, false, 0, 0, 0.0, $e->reason);

            throw $e;
        }

        $id = $this->usage->record($providerId, $sourceId, $purpose, true, $response->inputTokens, $response->outputTokens, $this->cost($provider, $response->inputTokens, $response->outputTokens), null);

        return $response->withRequestId($id);
    }

    /**
     * What a request would use at most, for the administrator to see before "analyse now".
     *
     * @return array{inputTokens: int, maxOutputTokens: int, maxCost: float, currency: string}
     *
     * @throws AiException when the provider is missing
     */
    public function estimate(int $providerId, AiRequest $request): array
    {
        $provider = $this->providers->find($providerId);

        if ($provider === null) {
            throw new AiException(AiException::NOT_CONFIGURED, 'The provider is missing.');
        }

        $input  = $request->estimatedInputTokens();
        $output = min($request->maxOutputTokens, $this->limits->maxOutputTokens);

        return ['inputTokens' => $input, 'maxOutputTokens' => $output, 'maxCost' => $this->cost($provider, $input, $output), 'currency' => (string) $provider['currency']];
    }

    /**
     * @param array<string, mixed> $provider
     */
    private function cost(array $provider, int $input, int $output): float
    {
        return $input * (float) $provider['input_price'] / self::ONE_MILLION + $output * (float) $provider['output_price'] / self::ONE_MILLION;
    }

    private function checkLimits(int $sourceId, int $tokens, float $cost): void
    {
        $month = $this->usage->thisMonth();

        $reached = match (true) {
            $this->usage->sourceRequestsToday($sourceId) >= $this->limits->requestsPerSourcePerDay => 'the daily limit of the source',
            $month['requests'] >= $this->limits->monthlyRequests => 'the monthly request limit',
            $month['tokens'] + $tokens > $this->limits->monthlyTokens => 'the monthly token limit',
            $month['cost'] + $cost > $this->limits->monthlyBudget + 1e-9 => 'the monthly budget',
            default => null,
        };

        if ($reached !== null) {
            throw new AiException(AiException::LIMIT_REACHED, "AI use stopped: {$reached}.");
        }
    }
}
