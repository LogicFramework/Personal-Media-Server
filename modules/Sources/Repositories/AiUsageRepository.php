<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;

/**
 * Every AI request, for limits and cost (EXT-07). Only counts and an error code are
 * stored: no prompt, page, answer or key.
 */
final class AiUsageRepository extends Repository
{
    public function record(?int $providerId, ?int $sourceId, string $purpose, bool $ok, int $inputTokens, int $outputTokens, float $cost, ?string $error): int
    {
        $row = $this->row(
            'INSERT INTO ' . $this->table('ai_requests') . ' (provider_id, source_id, purpose, status, input_tokens, output_tokens, estimated_cost, error) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$providerId, $sourceId, substr($purpose, 0, 60), $ok ? 'ok' : 'failed', $inputTokens, $outputTokens, $cost, $error],
        );

        return (int) $row['id'];
    }

    /**
     * @return array{requests: int, tokens: int, cost: float} calls that reached a provider this calendar month (UTC)
     */
    public function thisMonth(): array
    {
        $row = $this->row(
            'SELECT count(*) AS requests, COALESCE(sum(input_tokens + output_tokens), 0) AS tokens, COALESCE(sum(estimated_cost), 0) AS cost FROM ' . $this->table('ai_requests')
            . " WHERE created_at >= date_trunc('month', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'",
        );

        return ['requests' => (int) $row['requests'], 'tokens' => (int) $row['tokens'], 'cost' => (float) $row['cost']];
    }

    public function sourceRequestsToday(int $sourceId): int
    {
        return (int) $this->row(
            'SELECT count(*) AS n FROM ' . $this->table('ai_requests') . " WHERE source_id = ? AND created_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'",
            [$sourceId],
        )['n'];
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function recent(int $limit = 50): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('ai_requests') . ' ORDER BY id DESC LIMIT ?', [$limit]);
    }
}
