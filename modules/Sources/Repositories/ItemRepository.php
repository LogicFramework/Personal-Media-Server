<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;
use Modules\Sources\Discovery\ExternalItem;

/**
 * What sources published. Items are only added or refreshed here: a run that finds
 * less than before, or nothing, removes nothing (EXTERNAL-SOURCES §7).
 */
final class ItemRepository extends Repository
{
    /**
     * @param list<ExternalItem> $items
     *
     * @return array{added: int, seen: int}
     */
    public function record(int $sourceId, array $items): array
    {
        $added = 0;

        foreach ($items as $item) {
            $row = $this->row(
                'INSERT INTO ' . $this->table('external_items') . ' (source_id, kind, external_key, name, season_number, episode_number, published_at, canonical_url, enclosure_url)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (source_id, external_key) DO UPDATE SET
                     name = EXCLUDED.name, season_number = EXCLUDED.season_number, episode_number = EXCLUDED.episode_number,
                     published_at = COALESCE(EXCLUDED.published_at, ' . $this->table('external_items') . '.published_at),
                     canonical_url = EXCLUDED.canonical_url, enclosure_url = COALESCE(EXCLUDED.enclosure_url, ' . $this->table('external_items') . '.enclosure_url),
                     last_seen_at = now()
                 RETURNING (xmax = 0) AS inserted',
                [
                    $sourceId, $item->kind, $item->key(), $item->name, $item->seasonNumber, $item->episodeNumber,
                    $item->publishedAt?->format('Y-m-d H:i:sP'), $item->canonicalUrl, $item->enclosureUrl,
                ],
            );

            $added += ($row['inserted'] ?? false) === true || ($row['inserted'] ?? '') === 't' ? 1 : 0;
        }

        return ['added' => $added, 'seen' => count($items)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $sourceId, int $limit = 100): array
    {
        return $this->rows('SELECT * FROM ' . $this->table('external_items') . ' WHERE source_id = ? ORDER BY published_at DESC NULLS LAST, id DESC LIMIT ?', [$sourceId, $limit]);
    }
}
