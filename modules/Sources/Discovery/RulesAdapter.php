<?php

declare(strict_types=1);

namespace Modules\Sources\Discovery;

use Modules\Sources\Fetch\Fetcher;
use Modules\Sources\Repositories\RuleSetRepository;
use Modules\Sources\Rules\InvalidRules;
use Modules\Sources\Rules\RuleInterpreter;

/**
 * Applies a source's active extraction rules (method 5): stored, validated and
 * approved rules read the pages the administrator listed. It needs no AI, and
 * nothing here can create or change rules.
 */
final class RulesAdapter extends FetchingAdapter
{
    public function __construct(
        private readonly RuleSetRepository $rules,
        private readonly RuleInterpreter $interpreter = new RuleInterpreter(),
    ) {
    }

    public function method(): string
    {
        return 'rules';
    }

    public function discover(Fetcher $fetcher, SourceEndpoint $source): ?array
    {
        if ($source->sourceId === null || $source->rulePages === []) {
            return null;
        }

        $items = null;

        foreach ($source->rulePages as $pageType => $urls) {
            $active = $this->rules->active($source->sourceId, $pageType);

            if ($active === null) {
                continue;
            }

            foreach ($urls as $url) {
                $items = [...($items ?? []), ...$this->pages($fetcher, $source, $url, $active['rules'])];
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return list<ExternalItem>
     */
    private function pages(Fetcher $fetcher, SourceEndpoint $source, string $url, array $rules): array
    {
        $items = [];
        $max   = (int) ($rules['pagination']['max_pages'] ?? 1);

        for ($page = 1; $url !== null && $page <= $max; $page++) {
            $result = $this->page($fetcher, $source, $url);

            if ($result === null || ! str_contains($result->contentType, 'html')) {
                break;
            }

            try {
                $extraction = $this->interpreter->extract($result->body, $result->url, $rules);
            } catch (InvalidRules) {
                break;
            }

            $items = [...$items, ...$extraction->items];
            $url   = $extraction->nextUrl;
        }

        return $items;
    }
}
