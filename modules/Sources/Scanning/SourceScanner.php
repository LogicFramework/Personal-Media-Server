<?php

declare(strict_types=1);

namespace Modules\Sources\Scanning;

use App\Database\Flag;
use Closure;
use Modules\Sources\Ai\AiException;
use Modules\Sources\Analysis\AnalysisResult;
use Modules\Sources\Analysis\RuleAnalyzer;
use Modules\Sources\Discovery\DiscoveryChain;
use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Discovery\SourceEndpoint;
use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\FetchRules;
use Modules\Sources\Repositories\ItemRepository;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Repositories\SourceStateRepository;

/**
 * One scan of one source and what follows from it (EXTERNAL-SOURCES §7).
 *
 * Errors and bad runs are different things. A network failure, a server error, a
 * rate limit, a back-off or a block says nothing about the page layout: the run is
 * recorded, the next scan is scheduled, and no AI is ever asked (a block also
 * stops the source until an administrator resumes it). Only a run that reached the
 * source and found nothing usable, or far fewer items than before, is a bad run.
 * A bad run degrades the active rules (they stay in use) after the discovery chain
 * has already tried every method, and only the second bad run in a row asks the AI
 * for new rules. The new rules are a candidate; they replace the old ones by
 * themselves only when the administrator enabled that for this source and they
 * agree with the items already known. A failed regeneration starts a cool-down and,
 * after a few, leaves the source to an administrator. Nothing here deletes items.
 */
final class SourceScanner
{
    public const BAD_RUNS_BEFORE_REGENERATION = 2;
    public const MAX_REGENERATION_ATTEMPTS    = 3;
    public const COOLDOWN_SECONDS             = 21_600;

    /** A run with fewer items than this share of the last good run is bad, once the baseline is meaningful. */
    private const COLLAPSE_RATIO    = 0.3;
    private const COLLAPSE_BASELINE = 5;

    /**
     * @param Closure(): float $jitter a share between -0.1 and 0.1 added to the scan interval
     */
    public function __construct(
        private readonly Fetcher $fetcher,
        private readonly DiscoveryChain $chain,
        private readonly RuleSetRepository $rules,
        private readonly ItemRepository $items,
        private readonly SourceStateRepository $state,
        private readonly ?RuleAnalyzer $analyzer = null,
        private readonly ?Closure $jitter = null,
    ) {
    }

    public function scan(int $sourceId): ScanOutcome
    {
        $source = $this->state->find($sourceId);

        if ($source === null || ! $this->flag($source['enabled']) || $source['status'] === 'blocked') {
            return new ScanOutcome(ScanOutcome::SKIPPED);
        }

        $interval = (int) $source['scan_interval_minutes'] * 60;
        $config   = is_array($source['method_config']) ? $source['method_config'] : [];
        $fetch    = new FetchRules(array_values(array_map('strval', (array) $source['allowed_hosts'])));
        $pages    = $this->rulePages($config);
        $endpoint = new SourceEndpoint(
            (string) $source['base_url'],
            $fetch,
            array_values(array_map('strval', (array) ($config['feed_urls'] ?? []))),
            isset($config['api_adapter']) ? (string) $config['api_adapter'] : null,
            $sourceId,
            $pages,
        );
        $active = null;

        foreach (array_keys($pages) as $type) {
            $active ??= $this->rules->active($sourceId, $type);
        }

        $run = $this->state->startRun($sourceId, $active === null ? null : (int) $active['id']);

        try {
            $result = $this->chain->discover($this->fetcher, $endpoint, $source['method'] === null ? null : (string) $source['method']);
        } catch (FetchException $e) {
            return $this->stopped($sourceId, $run, $e, $interval);
        }

        $count     = count($result->items);
        $baseline  = (int) $source['last_item_count'];
        $collapsed = $result->found() && $baseline >= self::COLLAPSE_BASELINE && $count < $baseline * self::COLLAPSE_RATIO;

        if ($result->found() && ! $collapsed) {
            $recorded = $this->items->record($sourceId, $result->items, $result->method);
            $this->state->healthy($sourceId, $count, $result->method);
            $this->state->rememberShowTitles($sourceId, $result->titles);
            $this->state->finishRun($run, ScanOutcome::OK, $result->method, $count, $recorded['added'], 'ok');
            $this->state->scheduleNext($sourceId, $this->next($interval));

            return new ScanOutcome(ScanOutcome::OK, $count, $recorded['added']);
        }

        // A collapse still records what was found; it only counts as a bad run.
        $recorded = $result->found() ? $this->items->record($sourceId, $result->items, $result->method) : ['added' => 0, 'seen' => 0];
        $message  = $collapsed ? "The item count fell from {$baseline} to {$count}." : 'No usable items.';

        if ($active !== null) {
            $this->rules->degrade((int) $active['id']);
        }

        $bad          = $this->state->bad($sourceId);
        $regeneration = $bad >= self::BAD_RUNS_BEFORE_REGENERATION ? $this->regenerate($sourceId, $source, $fetch, $pages) : null;

        $this->state->finishRun($run, ScanOutcome::BAD, $result->method, $count, $recorded['added'], $message);
        $this->state->scheduleNext($sourceId, $this->next($interval));

        return new ScanOutcome(ScanOutcome::BAD, $count, $recorded['added'], $regeneration);
    }

    private function stopped(int $sourceId, int $run, FetchException $e, int $interval): ScanOutcome
    {
        if ($e->reason === FetchException::BLOCKED) {
            $this->state->block($sourceId);
            $this->state->finishRun($run, ScanOutcome::BLOCKED, null, 0, 0, 'The source blocked the server.');
            $this->state->scheduleNext($sourceId, $interval);

            return new ScanOutcome(ScanOutcome::BLOCKED);
        }

        // Retry later; the layout is not in question.
        $this->state->finishRun($run, ScanOutcome::ERROR, null, 0, 0, $e->reason);
        $this->state->scheduleNext($sourceId, max($e->retryAfter, min($interval, 3600)));

        return new ScanOutcome(ScanOutcome::ERROR);
    }

    /**
     * @param array<string, mixed>        $source
     * @param array<string, list<string>> $pages
     */
    private function regenerate(int $sourceId, array $source, FetchRules $fetch, array $pages): string
    {
        $providerId = $source['ai_provider_id'] === null ? null : (int) $source['ai_provider_id'];
        $type       = array_key_first($pages);

        if ($this->analyzer === null || $providerId === null || $type === null || $pages[$type] === []) {
            return ScanOutcome::REGENERATION_WAITING;
        }

        if ($this->rules->hasCandidate($sourceId, $type) || $this->state->coolingDown($sourceId) || (int) $source['regeneration_attempts'] >= self::MAX_REGENERATION_ATTEMPTS) {
            return ScanOutcome::REGENERATION_WAITING;
        }

        $reference = $this->reference($sourceId);

        try {
            $this->analyzer->sample($this->fetcher, $sourceId, $type, $fetch, $pages[$type]);
            $result = $this->analyzer->analyse($providerId, $sourceId, $type, $fetch, $reference);
        } catch (FetchException) {
            // The pages could not be fetched: that is an error, not a failed regeneration.
            return ScanOutcome::REGENERATION_WAITING;
        } catch (AiException) {
            return $this->failed($sourceId);
        }

        if ($result->status !== AnalysisResult::CANDIDATE || $result->ruleSetId === null) {
            return $this->failed($sourceId);
        }

        if ($this->flag($source['auto_activate']) && $reference !== []) {
            $this->rules->activate($result->ruleSetId, null);
            $this->state->healthy($sourceId, (int) $source['last_item_count'], null);

            return ScanOutcome::REGENERATED_ACTIVATED;
        }

        return ScanOutcome::REGENERATED_CANDIDATE;
    }

    private function failed(int $sourceId): string
    {
        $attempts = (int) ($this->state->find($sourceId)['regeneration_attempts'] ?? 0) + 1;
        $this->state->regenerationFailed($sourceId, self::COOLDOWN_SECONDS * $attempts, self::MAX_REGENERATION_ATTEMPTS);

        return ScanOutcome::REGENERATION_FAILED;
    }

    /**
     * @return list<ExternalItem> what the source published before, to check that new rules still read the same things
     */
    private function reference(int $sourceId): array
    {
        $reference = [];

        foreach ($this->items->latest($sourceId, 20) as $row) {
            $reference[] = new ExternalItem(
                (string) $row['kind'],
                (string) $row['name'],
                (string) $row['canonical_url'],
                $row['season_number'] === null ? null : (int) $row['season_number'],
                $row['episode_number'] === null ? null : (int) $row['episode_number'],
            );
        }

        return $reference;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, list<string>>
     */
    private function rulePages(array $config): array
    {
        $pages = [];

        foreach ((array) ($config['rule_pages'] ?? []) as $type => $urls) {
            $pages[(string) $type] = array_values(array_map('strval', (array) $urls));
        }

        return $pages;
    }

    private function next(int $interval): int
    {
        $share = $this->jitter === null ? random_int(-100, 100) / 1000 : ($this->jitter)();

        return (int) round($interval * (1 + max(-0.1, min(0.1, $share))));
    }

    private function flag(mixed $value): bool
    {
        return Flag::is($value) || $value === '1' || $value === 1;
    }
}
