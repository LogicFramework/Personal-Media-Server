<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;
use Modules\Sources\Rules\RuleSchema;
use Modules\Sources\Rules\ValidationReport;

/**
 * Rule sets with their version history (EXT-04). A rule set is added as a
 * candidate together with its validation report; only an administrator's approval
 * makes it the active one of its source and page type, the one before is retired,
 * and rollback activates an earlier version again. Nothing is ever deleted.
 */
final class RuleSetRepository extends Repository
{
    public function __construct(\CodeIgniter\Database\BaseConnection $db, private readonly RuleSchema $schema = new RuleSchema())
    {
        parent::__construct($db);
    }

    /**
     * @param array<string, mixed> $rules
     *
     * @return int the new rule set's id
     *
     * @throws \Modules\Sources\Rules\InvalidRules when the rules break the schema
     */
    public function addCandidate(int $sourceId, array $rules, string $origin, ValidationReport $report, ?string $fingerprint = null, ?int $aiRequestId = null): int
    {
        $this->schema->assertValid($rules);

        return $this->transaction(function () use ($sourceId, $rules, $origin, $report, $fingerprint, $aiRequestId): int {
            $type = (string) $rules['page_type'];
            $next = (int) ($this->row(
                'SELECT COALESCE(MAX(version), 0) + 1 AS next FROM ' . $this->table('extraction_rule_sets') . ' WHERE source_id = ? AND page_type = ?',
                [$sourceId, $type],
            )['next'] ?? 1);

            // A candidate that did not pass validation is kept for the record and cannot be approved.
            $row = $this->row(
                'INSERT INTO ' . $this->table('extraction_rule_sets') . ' (source_id, page_type, version, schema_version, rules, origin, status, validation_report, structure_fingerprint, ai_request_id)
                 VALUES (?, ?, ?, ?, ?::jsonb, ?, ?, ?::jsonb, ?, ?) RETURNING id',
                [
                    $sourceId, $type, $next, RuleSchema::VERSION, json_encode($rules, JSON_THROW_ON_ERROR), $origin,
                    $report->passed() ? 'candidate' : 'rejected', json_encode($report->toArray(), JSON_THROW_ON_ERROR), $fingerprint, $aiRequestId,
                ],
            );

            return (int) $row['id'];
        });
    }

    /**
     * Makes a validated candidate, or an earlier version, the active rule set. The one
     * it replaces is retired.
     *
     * @param int|null $adminId null for an automatic activation the administrator enabled for the source (Q-20)
     *
     * @throws \RuntimeException when the rule set is unknown or was rejected by validation
     */
    public function activate(int $ruleSetId, ?int $adminId): void
    {
        $this->transaction(function () use ($ruleSetId, $adminId): void {
            $set = $this->find($ruleSetId);

            if ($set === null || $set['status'] === 'rejected') {
                throw new \RuntimeException('That rule set cannot be activated.');
            }

            $this->execute(
                'UPDATE ' . $this->table('extraction_rule_sets') . " SET status = 'retired' WHERE source_id = ? AND page_type = ? AND status IN ('active', 'degraded') AND id <> ?",
                [$set['source_id'], $set['page_type'], $ruleSetId],
            );
            $this->execute(
                'UPDATE ' . $this->table('extraction_rule_sets') . " SET status = 'active', approved_by = ?, activated_at = now() WHERE id = ?",
                [$adminId, $ruleSetId],
            );
        });
    }

    /**
     * Activates the version before the active one, or the given version.
     *
     * @return int|null the id of the rule set now active, null when there is nothing to go back to
     */
    public function rollback(int $sourceId, string $pageType, int $adminId, ?int $version = null): ?int
    {
        return $this->transaction(function () use ($sourceId, $pageType, $adminId, $version): ?int {
            $current = $this->active($sourceId, $pageType);
            $target  = $version !== null
                ? $this->row('SELECT * FROM ' . $this->table('extraction_rule_sets') . " WHERE source_id = ? AND page_type = ? AND version = ? AND status <> 'rejected'", [$sourceId, $pageType, $version])
                : $this->row(
                    'SELECT * FROM ' . $this->table('extraction_rule_sets') . " WHERE source_id = ? AND page_type = ? AND version < ? AND status IN ('retired', 'candidate') ORDER BY version DESC LIMIT 1",
                    [$sourceId, $pageType, $current['version'] ?? PHP_INT_MAX],
                );

            if ($target === null || (int) $target['id'] === (int) ($current['id'] ?? 0)) {
                return null;
            }

            $this->activate((int) $target['id'], $adminId);

            return (int) $target['id'];
        });
    }

    /** Marks the active rule set as no longer working; it is still used until a better one is activated. */
    public function degrade(int $ruleSetId): void
    {
        $this->execute('UPDATE ' . $this->table('extraction_rule_sets') . " SET status = 'degraded' WHERE id = ? AND status = 'active'", [$ruleSetId]);
    }

    /** Whether a validated candidate of the page type already waits for an administrator. */
    public function hasCandidate(int $sourceId, string $pageType): bool
    {
        return $this->row('SELECT 1 AS found FROM ' . $this->table('extraction_rule_sets') . " WHERE source_id = ? AND page_type = ? AND status = 'candidate'", [$sourceId, $pageType]) !== null;
    }

    public function reject(int $ruleSetId): void
    {
        $this->execute('UPDATE ' . $this->table('extraction_rule_sets') . " SET status = 'rejected' WHERE id = ? AND status = 'candidate'", [$ruleSetId]);
    }

    /**
     * @return array<string, mixed>|null the rule set in use for the page type, with its rules decoded
     */
    public function active(int $sourceId, string $pageType): ?array
    {
        $row = $this->row(
            'SELECT * FROM ' . $this->table('extraction_rule_sets') . " WHERE source_id = ? AND page_type = ? AND status IN ('active', 'degraded')",
            [$sourceId, $pageType],
        );

        return $row === null ? null : $this->decoded($row);
    }

    /**
     * @return list<array<string, mixed>> every version of a page type, newest first, without the rules
     */
    public function versions(int $sourceId, string $pageType): array
    {
        return $this->rows(
            'SELECT id, version, origin, status, validation_report, approved_by, activated_at, created_at FROM ' . $this->table('extraction_rule_sets') . ' WHERE source_id = ? AND page_type = ? ORDER BY version DESC',
            [$sourceId, $pageType],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->row('SELECT * FROM ' . $this->table('extraction_rule_sets') . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->decoded($row);
    }

    /**
     * @return list<array{url: string, html: string}>
     */
    public function samples(int $sourceId, string $pageType): array
    {
        return array_map(
            static fn (array $r): array => ['url' => (string) $r['url'], 'html' => (string) $r['content_reduced']],
            $this->rows('SELECT url, content_reduced FROM ' . $this->table('page_samples') . ' WHERE source_id = ? AND page_type = ? ORDER BY fetched_at DESC LIMIT 5', [$sourceId, $pageType]),
        );
    }

    public function storeSample(int $sourceId, string $pageType, string $url, string $html): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('page_samples') . ' (source_id, page_type, url, content_reduced) VALUES (?, ?, ?, ?)
             ON CONFLICT (source_id, page_type, url) DO UPDATE SET content_reduced = EXCLUDED.content_reduced, fetched_at = now()',
            [$sourceId, $pageType, $url, $html],
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function decoded(array $row): array
    {
        $row['rules']             = json_decode((string) $row['rules'], true, 16, JSON_THROW_ON_ERROR);
        $row['validation_report'] = json_decode((string) $row['validation_report'], true, 16, JSON_THROW_ON_ERROR);

        return $row;
    }
}
