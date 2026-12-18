<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use DateTimeInterface;
use Modules\Activity\Services\ProfileList;

/**
 * The favorites and watchlist_items tables. Every method but follow() is limited
 * to one profile; follow() also moves what the lists of CustomListRepository hold.
 */
class ListRepository extends Repository
{
    /** Adding what is on the list keeps the time it was added first. */
    public function add(ProfileList $list, int $profileId, int $titleId, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table($list->table()) . ' (profile_id, title_id, created_at) VALUES (?, ?, ?)
             ON CONFLICT (profile_id, title_id) DO NOTHING',
            [$profileId, $titleId, $this->timestamp($at)],
        );
    }

    public function remove(ProfileList $list, int $profileId, int $titleId): void
    {
        $this->execute(
            'DELETE FROM ' . $this->table($list->table()) . ' WHERE profile_id = ? AND title_id = ?',
            [$profileId, $titleId],
        );
    }

    public function has(ProfileList $list, int $profileId, int $titleId): bool
    {
        return $this->rows(
            'SELECT 1 AS found FROM ' . $this->table($list->table()) . ' WHERE profile_id = ? AND title_id = ?',
            [$profileId, $titleId],
        ) !== [];
    }

    /**
     * @return array<int, string> when each title was added, by title id, latest first
     */
    public function all(ProfileList $list, int $profileId): array
    {
        $rows = $this->rows(
            'SELECT title_id, created_at FROM ' . $this->table($list->table()) . '
             WHERE profile_id = ? ORDER BY created_at DESC, title_id DESC',
            [$profileId],
        );
        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row['title_id']] = (string) $row['created_at'];
        }

        return $found;
    }

    /**
     * Moves what every profile keeps of one title to others that took over.
     *
     * @param non-empty-list<int> $toTitleIds
     */
    public function follow(int $fromTitleId, array $toTitleIds): void
    {
        foreach (ProfileList::cases() as $list) {
            $table = $this->table($list->table());

            foreach ($toTitleIds as $to) {
                $this->execute(
                    "INSERT INTO {$table} (profile_id, title_id, created_at)
                     SELECT profile_id, ?, created_at FROM {$table} WHERE title_id = ?
                     ON CONFLICT (profile_id, title_id) DO NOTHING",
                    [$to, $fromTitleId],
                );
            }

            $this->execute("DELETE FROM {$table} WHERE title_id = ?", [$fromTitleId]);
        }

        // And the lists a person named themselves.
        (new CustomListRepository($this->db))->follow($fromTitleId, $toTitleIds);
    }
}
