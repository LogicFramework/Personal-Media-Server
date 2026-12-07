<?php

declare(strict_types=1);

namespace Modules\Sources\Analysis;

use Modules\Sources\Ai\AiException;
use Modules\Sources\Ai\AiGate;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Rules\RuleSchema;
use Modules\Sources\Rules\RuleValidator;

/**
 * AI structure analysis, the last resort of the discovery chain (EXTERNAL-SOURCES §2, §5):
 * fetch sample pages through the fetcher, reduce them, ask a model for extraction
 * rules, and treat the answer as a candidate that must pass the schema and the
 * validation on the samples. The model's answer is data: only a rule set that
 * satisfies the schema is stored, only as a candidate, and an administrator alone
 * activates it. This class writes nothing else (no source setting, no allowlist,
 * no schedule, no budget).
 */
final class RuleAnalyzer
{
    public const PURPOSE = 'analyse';

    public function __construct(
        private readonly AiGate $gate,
        private readonly RuleSetRepository $rules,
        private readonly PageReducer $reducer = new PageReducer(),
        private readonly AnalysisPrompt $prompt = new AnalysisPrompt(),
        private readonly RuleSchema $schema = new RuleSchema(),
        private readonly RuleValidator $validator = new RuleValidator(),
    ) {
    }

    /**
     * Fetches and reduces the sample pages and stores them. Nothing is sent to a model.
     *
     * @param list<string> $urls at most three pages of the same kind
     *
     * @return list<array{url: string, html: string}> the reduced pages
     *
     * @throws FetchException when the fetcher stops
     */
    public function sample(Fetcher $fetcher, int $sourceId, string $pageType, FetchRules $source, array $urls): array
    {
        $samples = [];

        foreach (array_slice($urls, 0, 3) as $url) {
            $page = $fetcher->get($url, $source);

            if (! str_contains($page->contentType, 'html')) {
                continue;
            }

            $reduced   = $this->reducer->reduce($page->body);
            $samples[] = ['url' => $page->url, 'html' => $reduced];
            $this->rules->storeSample($sourceId, $pageType, $page->url, $reduced);
        }

        return $samples;
    }

    /**
     * What an analysis of the stored samples would use at most; nothing is sent.
     *
     * @return array{inputTokens: int, maxOutputTokens: int, maxCost: float, currency: string}
     */
    public function estimate(int $providerId, int $sourceId, string $pageType): array
    {
        return $this->gate->estimate($providerId, $this->request($sourceId, $pageType));
    }

    /**
     * Asks the model for rules for the stored samples and records the outcome.
     *
     * @param list<\Modules\Sources\Discovery\ExternalItem> $reference items another method found, for the agreement check
     *
     * @throws AiException when the gate or the provider stops the request
     */
    public function analyse(int $providerId, int $sourceId, string $pageType, FetchRules $source, array $reference = []): AnalysisResult
    {
        $samples = $this->rules->samples($sourceId, $pageType);

        if ($samples === []) {
            throw new AiException(AiException::NOT_CONFIGURED, 'There are no sample pages to analyse.');
        }

        $response = $this->gate->call($providerId, $sourceId, self::PURPOSE, $this->request($sourceId, $pageType));
        $answer   = $response->json;

        // The answer is the rule set itself; the schema rejects every key it does not know.
        $errors = $this->schema->errors($answer);

        if ($errors !== [] || ($answer['page_type'] ?? null) !== $pageType) {
            return new AnalysisResult(AnalysisResult::INVALID, null, null, $errors !== [] ? array_slice($errors, 0, 10) : ['The rules are for another page type.'], $response->requestId);
        }

        $report = $this->validator->validate($answer, $samples, $source, $reference);
        $id     = $this->rules->addCandidate($sourceId, $answer, 'ai', $report, $this->reducer->fingerprint($samples[0]['html']), $response->requestId);

        return new AnalysisResult($report->passed() ? AnalysisResult::CANDIDATE : AnalysisResult::REJECTED, $id, $report, [], $response->requestId);
    }

    private function request(int $sourceId, string $pageType): \Modules\Sources\Ai\AiRequest
    {
        return $this->prompt->build($pageType, array_column($this->rules->samples($sourceId, $pageType), 'html'));
    }
}
