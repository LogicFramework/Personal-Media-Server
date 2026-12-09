<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;

/**
 * What the scheduler and the self-healing logic remember about a source: its health,
 * the failed regeneration attempts and their cool-down, the next scan, and the record
 * of every scan. Only this class writes those columns.
 */
final class SourceStateRepository extends Repository
{
    /**
     * @return array<string, mixed>|null
     */
    public function find(int $sourceId): ?array
    {
        $row = $this->row('SELECT * FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        if ($row === null) {
            return null;
        }

        foreach (['allowed_hosts', 'method_config'] as $column) {
            $row[$column] = json_decode((string) $row[$column], true, 16, JSON_THROW_ON_ERROR);
        }

        return $row;
    }

    /**
     * @return list<int> enabled sources that are due, oldest due first; blocked sources wait for an administrator.
     *                   A source is scanned once to learn its shows and after that only while somebody follows one of them.
     */
    public function due(int $limit = 50): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->rows(
                'SELECT id FROM ' . $this->table('external_sources') . "
                 WHERE enabled AND status <> 'blocked' AND (next_scan_at IS NULL OR next_scan_at <= now())
                   AND (last_scan_at IS NULL OR EXISTS (
                       SELECT 1 FROM " . $this->table('external_items') . ' i
                       JOIN ' . $this->table('tracked_series') . ' t ON t.search_name = pms_fold(i.name)
                       JOIN ' . $this->table('series_follows') . ' f ON f.series_id = t.id
                       WHERE i.source_id = ' . $this->table('external_sources') . ".id))
                 ORDER BY next_scan_at NULLS FIRST, id LIMIT ?",
                [$limit],
            ),
        );
    }

    public function startRun(int $sourceId, ?int $ruleSetId): int
    {
        $row = $this->row('INSERT INTO ' . $this->table('source_scan_runs') . ' (source_id, rule_set_id) VALUES (?, ?) RETURNING id', [$sourceId, $ruleSetId]);

        return (int) $row['id'];
    }

    public function finishRun(int $runId, string $status, ?string $method, int $found, int $added, string $message): void
    {
        $this->execute(
            'UPDATE ' . $this->table('source_scan_runs') . ' SET status = ?, method = ?, items_found = ?, items_added = ?, message = ?, finished_at = now() WHERE id = ?',
            [$status, $method, $found, $added, $this->cleanText($message, 500), $runId],
        );
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function runs(int $sourceId, int $limit = 20): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('source_scan_runs') . ' WHERE source_id = ? ORDER BY id DESC LIMIT ?', [$sourceId, $limit]);
    }

    public function scheduleNext(int $sourceId, int $afterSeconds): void
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . ' SET next_scan_at = seconds_from_now(?), last_scan_at = now() WHERE id = ?',
            [max(0, $afterSeconds), $sourceId],
        );
    }

    /** A good run: the source is healthy again and the item count becomes the new baseline. */
    public function healthy(int $sourceId, int $itemCount, ?string $method): void
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . " SET status = 'ok', consecutive_bad_runs = 0, regeneration_attempts = 0, regeneration_cooldown_until = NULL,
                last_item_count = ?, method = COALESCE(method, ?) WHERE id = ? AND status <> 'blocked'",
            [$itemCount, $method, $sourceId],
        );
    }

    /** A run that found nothing usable. @return int the number of consecutive bad runs now */
    public function bad(int $sourceId): int
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . " SET consecutive_bad_runs = consecutive_bad_runs + 1,
                status = CASE WHEN status = 'needs_attention' THEN status ELSE 'degraded' END WHERE id = ?",
            [$sourceId],
        );
        $row = $this->row('SELECT consecutive_bad_runs FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        return (int) ($row['consecutive_bad_runs'] ?? 0);
    }

    /**
     * The titles the show pages give, kept with the source. A source that still has the name
     * made from its host and has one show page takes that show's title as its name.
     *
     * @param array<string, string> $titles page address => title
     */
    public function rememberShowTitles(int $sourceId, array $titles): void
    {
        if ($titles === []) {
            return;
        }

        $row = $this->row('SELECT name, base_url, method_config FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        if ($row === null) {
            return;
        }

        $config                = is_array($decoded = json_decode((string) $row['method_config'], true)) ? $decoded : [];
        $config['show_titles'] = $titles;
        $pages                 = (array) ($config['rule_pages']['episode_list'] ?? []);
        $host                  = (string) preg_replace('/^www\d*\./', '', strtolower((string) parse_url((string) $row['base_url'], PHP_URL_HOST)));
        $name                  = count($pages) === 1 && mb_strtolower((string) $row['name']) === $host ? (string) (reset($titles) ?: $row['name']) : (string) $row['name'];

        $this->execute(
            'UPDATE ' . $this->table('external_sources') . ' SET method_config = ?, name = ? WHERE id = ?',
            [json_encode((object) $config, JSON_THROW_ON_ERROR), mb_substr($name, 0, 80), $sourceId],
        );
    }

    public function block(int $sourceId): void
    {
        $this->execute('UPDATE ' . $this->table('external_sources') . " SET status = 'blocked' WHERE id = ?", [$sourceId]);
    }

    /** An administrator looked at a blocked or stuck source and wants it scanned again, once, whoever follows what. */
    public function resume(int $sourceId): void
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . " SET status = 'ok', consecutive_bad_runs = 0, regeneration_attempts = 0, regeneration_cooldown_until = NULL, next_scan_at = now(), last_scan_at = NULL WHERE id = ?",
            [$sourceId],
        );
    }

    /**
     * A regeneration that produced nothing usable: the next try waits, and after too many
     * the source needs an administrator.
     *
     * @return int the attempts made so far
     */
    public function regenerationFailed(int $sourceId, int $cooldownSeconds, int $maxAttempts): int
    {
        $this->execute(
            'UPDATE ' . $this->table('external_sources') . " SET regeneration_attempts = regeneration_attempts + 1,
                regeneration_cooldown_until = seconds_from_now(?),
                status = CASE WHEN regeneration_attempts + 1 >= ? THEN 'needs_attention' ELSE status END
             WHERE id = ?",
            [$cooldownSeconds, $maxAttempts, $sourceId],
        );
        $row = $this->row('SELECT regeneration_attempts FROM ' . $this->table('external_sources') . ' WHERE id = ?', [$sourceId]);

        return (int) ($row['regeneration_attempts'] ?? 0);
    }

    public function coolingDown(int $sourceId): bool
    {
        return $this->row('SELECT 1 AS cooling FROM ' . $this->table('external_sources') . ' WHERE id = ? AND regeneration_cooldown_until > now()', [$sourceId]) !== null;
    }
}
