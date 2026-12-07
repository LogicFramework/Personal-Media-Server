<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use Modules\Sources\Discovery\ExternalItem;
use Modules\Sources\Discovery\ItemValidator;
use Modules\Sources\Fetch\FetchRules;

/**
 * Judges a rule set on stored page samples, without any AI (EXTERNAL-SOURCES §6):
 * the schema, enough items with their required fields, plausible values on the
 * source's hosts, agreement with what is already known, and the time it takes.
 */
final class RuleValidator
{
    private const SAMPLE_BUDGET_SECONDS = 5.0;

    public function __construct(
        private readonly RuleSchema $schema = new RuleSchema(),
        private readonly RuleInterpreter $interpreter = new RuleInterpreter(),
        private readonly ItemValidator $items = new ItemValidator(),
        private readonly int $minItems = 3,
        private readonly float $fillRate = 0.9,
    ) {
    }

    /**
     * @param array<string, mixed>                       $rules
     * @param list<array{url: string, html: string}>     $samples
     * @param list<ExternalItem>                         $reference items another method or an earlier rule set found, for the agreement check
     */
    public function validate(array $rules, array $samples, FetchRules $source, array $reference = []): ValidationReport
    {
        $errors = $this->schema->errors($rules);
        $checks = [$this->check('schema', $errors === [], $errors === [] ? 'The rules use only allowed operations.' : implode(' ', array_slice($errors, 0, 5)))];

        if ($errors !== []) {
            return new ValidationReport($checks, 0, []);
        }

        $start      = microtime(true);
        $extracted  = [];
        $nodes      = 0;
        $dates      = 0;
        $unreadable = 0;

        foreach ($samples as $sample) {
            $result     = $this->interpreter->extract($sample['html'], $sample['url'], $rules);
            $extracted  = [...$extracted, ...$result->items];
            $nodes     += $result->nodes;
            $dates     += $result->filled['published_at'] ?? 0;
            $unreadable += $result->unreadable;
        }

        $elapsed = microtime(true) - $start;
        $valid   = $this->items->valid($extracted, $source);

        $checks[] = $this->check('count', count($valid) >= $this->minItems, count($valid) . " valid items (at least {$this->minItems} wanted).");
        $checks[] = $this->check('required_fields', $nodes > 0 && count($extracted) / $nodes >= $this->fillRate, count($extracted) . " of {$nodes} matched elements gave a name and an address.");
        $checks[] = $this->check('plausible', $extracted !== [] && count($valid) / count($extracted) >= $this->fillRate, count($valid) . ' of ' . count($extracted) . ' items have plausible numbers and addresses on the source.');

        if (isset($rules['fields']['published_at'])) {
            $checks[] = $this->check('dates', $nodes > 0 && $dates / $nodes >= 0.8, "{$dates} of {$nodes} elements gave a readable date ({$unreadable} values could not be read).");
        }

        if ($reference !== []) {
            $known = array_map(static fn (ExternalItem $i): string => $i->canonicalUrl, $reference);
            $found = array_map(static fn (ExternalItem $i): string => $i->canonicalUrl, $valid);
            $both  = count(array_intersect($known, $found));
            $least = (int) ceil(min(count($known), count($found)) / 2);

            $checks[] = $this->check('agreement', $both >= $least && $both > 0, "{$both} of the known items were also found.");
        }

        $checks[] = $this->check('time', $elapsed <= self::SAMPLE_BUDGET_SECONDS, sprintf('%.2f seconds for %d sample(s).', $elapsed, count($samples)));

        return new ValidationReport($checks, count($valid), array_map(static fn (ExternalItem $i): array => [
            'kind'    => $i->kind,
            'name'    => $i->name,
            'season'  => $i->seasonNumber,
            'episode' => $i->episodeNumber,
            'date'    => $i->publishedAt?->format('Y-m-d'),
            'url'     => $i->canonicalUrl,
        ], array_slice($valid, 0, 10)));
    }

    /**
     * @return array{check: string, passed: bool, detail: string}
     */
    private function check(string $name, bool $passed, string $detail): array
    {
        return ['check' => $name, 'passed' => $passed, 'detail' => $detail];
    }
}
