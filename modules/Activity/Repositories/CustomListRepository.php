<?php

declare(strict_types=1);

namespace Modules\Activity\Repositories;

use DateTimeInterface;

/**
 * The custom_lists, custom_list_items and custom_list_shares tables. The owner is a profile; the
 * accounts a list is shared with only read it. Whether someone may change or see a list is the
 * service's decision.
 */
class CustomListRepository extends Repository
{
    public function create(int $profileId, string $name, DateTimeInterface $at): int
    {
        $this->execute(
            'INSERT INTO ' . $this->table('custom_lists') . ' (profile_id, name, created_at, updated_at) VALUES (?, ?, ?, ?)',
            [$profileId, $name, $this->timestamp($at), $this->timestamp($at)],
        );

        return (int) $this->db->insertID();
    }

    public function rename(int $listId, string $name, DateTimeInterface $at): void
    {
        $this->execute('UPDATE ' . $this->table('custom_lists') . ' SET name = ?, updated_at = ? WHERE id = ?', [$name, $this->timestamp($at), $listId]);
    }

    public function delete(int $listId): void
    {
        $this->execute('DELETE FROM ' . $this->table('custom_lists') . ' WHERE id = ?', [$listId]);
    }

    /**
     * @return array{id: int, profile_id: int, user_id: int, owner: string, name: string}|null
     */
    public function find(int $listId): ?array
    {
        $row = $this->rows(
            'SELECT l.id, l.profile_id, l.name, p.user_id, p.name AS owner FROM ' . $this->table('custom_lists') . ' AS l
             JOIN ' . $this->table('profiles') . ' AS p ON p.id = l.profile_id WHERE l.id = ?',
            [$listId],
        )[0] ?? null;

        return $row === null ? null : [
            'id' => (int) $row['id'], 'profile_id' => (int) $row['profile_id'], 'user_id' => (int) $row['user_id'],
            'owner' => (string) $row['owner'], 'name' => (string) $row['name'],
        ];
    }

    /**
     * @return list<array{id: int, name: string}> the lists of a profile, by name
     */
    public function ofProfile(int $profileId): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $this->rows(
            'SELECT id, name FROM ' . $this->table('custom_lists') . ' WHERE profile_id = ? ORDER BY name COLLATE NOCASE, id',
            [$profileId],
        ));
    }

    /**
     * @return list<array{id: int, name: string, owner: string}> the lists shared with an account, by name
     */
    public function sharedWith(int $userId): array
    {
        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'owner' => (string) $row['owner']], $this->rows(
            'SELECT l.id, l.name, p.name AS owner FROM ' . $this->table('custom_list_shares') . ' AS s
             JOIN ' . $this->table('custom_lists') . ' AS l ON l.id = s.list_id
             JOIN ' . $this->table('profiles') . ' AS p ON p.id = l.profile_id
             WHERE s.user_id = ? AND p.user_id <> ? ORDER BY l.name COLLATE NOCASE, l.id',
            [$userId, $userId],
        ));
    }

    public function countOf(int $profileId): int
    {
        return (int) ($this->rows('SELECT count(*) AS n FROM ' . $this->table('custom_lists') . ' WHERE profile_id = ?', [$profileId])[0]['n'] ?? 0);
    }

    /**
     * @return list<int> the titles of a list in the owner's order
     */
    public function items(int $listId): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT title_id FROM ' . $this->table('custom_list_items') . ' WHERE list_id = ? ORDER BY position, added_at, title_id',
            [$listId],
        ), 'title_id'));
    }

    /**
     * @param list<int> $listIds
     *
     * @return array<int, list<int>> the titles of each list in order, by list id
     */
    public function itemsOf(array $listIds): array
    {
        $found = array_fill_keys($listIds, []);

        if ($listIds !== []) {
            foreach (
                $this->rows(
                    'SELECT list_id, title_id FROM ' . $this->table('custom_list_items') . ' WHERE list_id IN ? ORDER BY list_id, position, added_at, title_id',
                    [$listIds],
                ) as $row
            ) {
                $found[(int) $row['list_id']][] = (int) $row['title_id'];
            }
        }

        return $found;
    }

    /** Puts a title at the end of a list; one already on it stays where it is. */
    public function add(int $listId, int $titleId, DateTimeInterface $at): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('custom_list_items') . ' (list_id, title_id, position, added_at)
             SELECT ?, ?, COALESCE(MAX(position), 0) + 1, ? FROM ' . $this->table('custom_list_items') . ' WHERE list_id = ?
             ON CONFLICT (list_id, title_id) DO NOTHING',
            [$listId, $titleId, $this->timestamp($at), $listId],
        );
    }

    public function remove(int $listId, int $titleId): void
    {
        $this->execute('DELETE FROM ' . $this->table('custom_list_items') . ' WHERE list_id = ? AND title_id = ?', [$listId, $titleId]);
    }

    /**
     * Numbers the titles of a list in this order.
     *
     * @param list<int> $titleIds every title of the list
     */
    public function order(int $listId, array $titleIds): void
    {
        foreach ($titleIds as $position => $titleId) {
            $this->execute(
                'UPDATE ' . $this->table('custom_list_items') . ' SET position = ? WHERE list_id = ? AND title_id = ?',
                [$position + 1, $listId, $titleId],
            );
        }
    }

    /**
     * @return list<int> the accounts a list is shared with
     */
    public function shares(int $listId): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT user_id FROM ' . $this->table('custom_list_shares') . ' WHERE list_id = ? ORDER BY user_id',
            [$listId],
        ), 'user_id'));
    }

    /**
     * @param list<int> $userIds
     */
    public function share(int $listId, array $userIds): void
    {
        $this->execute('DELETE FROM ' . $this->table('custom_list_shares') . ' WHERE list_id = ?', [$listId]);

        foreach ($userIds as $userId) {
            $this->execute('INSERT INTO ' . $this->table('custom_list_shares') . ' (list_id, user_id) VALUES (?, ?)', [$listId, $userId]);
        }
    }

    /**
     * @return list<int> the lists of a profile that hold a title
     */
    public function holding(int $profileId, int $titleId): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT l.id FROM ' . $this->table('custom_lists') . ' AS l
             JOIN ' . $this->table('custom_list_items') . ' AS i ON i.list_id = l.id
             WHERE l.profile_id = ? AND i.title_id = ?',
            [$profileId, $titleId],
        ), 'id'));
    }

    /**
     * Moves the place of one title on every list to others that took over, as ListRepository::follow().
     *
     * @param non-empty-list<int> $toTitleIds
     */
    public function follow(int $fromTitleId, array $toTitleIds): void
    {
        $items = $this->table('custom_list_items');

        foreach ($toTitleIds as $to) {
            $this->execute(
                "INSERT INTO {$items} (list_id, title_id, position, added_at)
                 SELECT list_id, ?, position, added_at FROM {$items} WHERE title_id = ?
                 ON CONFLICT (list_id, title_id) DO NOTHING",
                [$to, $fromTitleId],
            );
        }

        $this->execute("DELETE FROM {$items} WHERE title_id = ?", [$fromTitleId]);
    }
}
