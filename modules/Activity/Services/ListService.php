<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\I18n\Time;
use Modules\Activity\Repositories\CustomListRepository;
use Modules\Activity\Repositories\ListRepository;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\TitleContext;
use Modules\Library\Services\Actor;

/**
 * Favorites and watchlist of one profile (ACT-02), and the lists a person names themselves:
 * movies and shows of libraries the account may see. What it may no longer see stays stored and
 * is left out, also of a list shared with another account: a reader sees and counts only the
 * titles their own libraries hold.
 */
class ListService
{
    /** Lists a person may keep, and titles one list may hold. */
    public const MAX_LISTS = 100;

    public const MAX_ITEMS = 1000;

    public const MAX_NAME = 100;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly ListRepository $lists,
        private readonly ?CustomListRepository $custom = null,
    ) {
    }

    /**
     * @throws ActivityException
     */
    public function set(Actor $actor, int $profileId, ProfileList $list, int $titleId, bool $listed): void
    {
        $context = $this->catalog->contexts($actor, [$titleId])[$titleId] ?? throw ActivityException::titleNotFound();

        if ($context->title->id !== $context->top->id) {
            throw ActivityException::notListable();
        }

        if ($listed) {
            $this->lists->add($list, $profileId, $titleId, Time::now('UTC'));
        } else {
            $this->lists->remove($list, $profileId, $titleId);
        }
    }

    public function has(int $profileId, ProfileList $list, int $titleId): bool
    {
        return $this->lists->has($list, $profileId, $titleId);
    }

    /**
     * Everything stored, visible or not: the caller limits it to what may be seen.
     *
     * @return array<int, string> when each title was added, by title id, latest first
     */
    public function addedAt(int $profileId, ProfileList $list): array
    {
        return $this->lists->all($list, $profileId);
    }

    /**
     * @return list<array{context: TitleContext, addedAt: string}> what the account may see, latest first
     */
    public function entries(Actor $actor, int $profileId, ProfileList $list): array
    {
        $added    = $this->lists->all($list, $profileId);
        $contexts = $this->catalog->contexts($actor, array_keys($added));
        $entries  = [];

        foreach ($added as $id => $at) {
            if (isset($contexts[$id])) {
                $entries[] = ['context' => $contexts[$id], 'addedAt' => $at];
            }
        }

        return $entries;
    }

    /**
     * @throws ActivityException a name that is empty or too long, or too many lists
     *
     * @return int the new list
     */
    public function createList(int $profileId, string $name): int
    {
        $name = $this->name($name);

        if ($this->custom()->countOf($profileId) >= self::MAX_LISTS) {
            throw ActivityException::tooMany();
        }

        return $this->custom()->create($profileId, $name, Time::now('UTC'));
    }

    /**
     * The lists of a person, and those other accounts shared with theirs, each with how many of
     * its titles this account may see.
     *
     * @return array{
     *     own: list<array{id: int, name: string, count: int, sharedWith: list<int>}>,
     *     shared: list<array{id: int, name: string, owner: string, count: int}>
     * }
     */
    public function customLists(Actor $actor, int $profileId): array
    {
        $own    = $this->custom()->ofProfile($profileId);
        $shared = $this->custom()->sharedWith($actor->userId);
        $items  = $this->custom()->itemsOf([...array_column($own, 'id'), ...array_column($shared, 'id')]);
        $seen   = $this->catalog->contexts($actor, array_values(array_unique(array_merge([], ...array_values($items)))));
        $count  = static fn (int $id): int => count(array_filter($items[$id] ?? [], static fn (int $title): bool => isset($seen[$title])));

        return [
            'own'    => array_map(fn (array $list): array => $list + ['count' => $count($list['id']), 'sharedWith' => $this->custom()->shares($list['id'])], $own),
            'shared' => array_map(static fn (array $list): array => $list + ['count' => $count($list['id'])], $shared),
        ];
    }

    /**
     * One list, for its owner or an account it is shared with, with the titles this account may see
     * in the owner's order.
     *
     * @return array{id: int, name: string, owner: string, mine: bool, sharedWith: list<int>, entries: list<TitleContext>}
     *
     * @throws ActivityException not found: no such list, or one the account may not read
     */
    public function customList(Actor $actor, int $profileId, int $listId): array
    {
        $list = $this->readable($actor, $profileId, $listId);
        $ids  = $this->custom()->items($listId);
        $seen = $this->catalog->contexts($actor, $ids);
        $mine = $list['profile_id'] === $profileId;

        return [
            'id'         => $list['id'],
            'name'       => $list['name'],
            'owner'      => $list['owner'],
            'mine'       => $mine,
            // Who else reads it is the owner's business only.
            'sharedWith' => $mine ? $this->custom()->shares($listId) : [],
            'entries'    => array_values(array_filter(array_map(static fn (int $id): ?TitleContext => $seen[$id] ?? null, $ids))),
        ];
    }

    /** @throws ActivityException */
    public function renameList(int $profileId, int $listId, string $name): void
    {
        $this->owned($profileId, $listId);
        $this->custom()->rename($listId, $this->name($name), Time::now('UTC'));
    }

    /** @throws ActivityException */
    public function deleteList(int $profileId, int $listId): void
    {
        $this->owned($profileId, $listId);
        $this->custom()->delete($listId);
    }

    /**
     * Puts a movie or show the owner may see at the end of their list.
     *
     * @throws ActivityException
     */
    public function addToList(Actor $actor, int $profileId, int $listId, int $titleId): void
    {
        $this->owned($profileId, $listId);
        $context = $this->catalog->contexts($actor, [$titleId])[$titleId] ?? throw ActivityException::titleNotFound();

        if ($context->title->id !== $context->top->id) {
            throw ActivityException::notListable();
        }

        $items = $this->custom()->items($listId);

        if (! in_array($titleId, $items, true) && count($items) >= self::MAX_ITEMS) {
            throw ActivityException::tooMany();
        }

        $this->custom()->add($listId, $titleId, Time::now('UTC'));
    }

    /** @throws ActivityException */
    public function removeFromList(int $profileId, int $listId, int $titleId): void
    {
        $this->owned($profileId, $listId);
        $this->custom()->remove($listId, $titleId);
    }

    /**
     * Moves one title a step up (-1) or down (1) among those the owner sees.
     *
     * @throws ActivityException
     */
    public function moveInList(Actor $actor, int $profileId, int $listId, int $titleId, int $step): void
    {
        $this->owned($profileId, $listId);
        $ids     = $this->custom()->items($listId);
        $visible = array_keys($this->catalog->contexts($actor, $ids));
        $shown   = array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $visible, true)));
        $at      = array_search($titleId, $shown, true);
        $to      = $at === false ? false : $at + ($step < 0 ? -1 : 1);

        if ($at === false || $to < 0 || $to >= count($shown)) {
            return;
        }

        [$shown[$at], $shown[$to]] = [$shown[$to], $shown[$at]];
        $this->orderList($actor, $profileId, $listId, $shown);
    }

    /**
     * Puts the titles of a list in this order. Titles the owner cannot see any more keep their
     * place after these; ids that are not on the list are ignored.
     *
     * @param list<int> $titleIds
     *
     * @throws ActivityException
     */
    public function orderList(Actor $actor, int $profileId, int $listId, array $titleIds): void
    {
        $this->owned($profileId, $listId);
        $ids   = $this->custom()->items($listId);
        $first = array_values(array_unique(array_filter($titleIds, static fn (int $id): bool => in_array($id, $ids, true))));

        $this->custom()->order($listId, [...$first, ...array_values(array_diff($ids, $first))]);
    }

    /**
     * Lets these accounts read the list, and no others.
     *
     * @param list<int> $userIds
     *
     * @throws ActivityException an account that is not one of the server's, or the owner's own
     */
    public function shareList(int $profileId, int $listId, array $userIds, int $ownerUserId): void
    {
        $this->owned($profileId, $listId);
        $known  = array_column(service('accounts')->all(), 'id');
        $userIds = array_values(array_unique($userIds));

        foreach ($userIds as $userId) {
            if ($userId === $ownerUserId || ! in_array($userId, $known, true)) {
                throw ActivityException::shareWith();
            }
        }

        $this->custom()->share($listId, $userIds);
    }

    /**
     * @return list<array{id: int, name: string}> the lists of a person, by name
     */
    public function ownLists(int $profileId): array
    {
        return $this->custom()->ofProfile($profileId);
    }

    /**
     * @return list<int> the lists of a person that hold a title
     */
    public function listsHolding(int $profileId, int $titleId): array
    {
        return $this->custom()->holding($profileId, $titleId);
    }

    /**
     * @return array{id: int, profile_id: int, user_id: int, owner: string, name: string}
     *
     * @throws ActivityException
     */
    private function readable(Actor $actor, int $profileId, int $listId): array
    {
        $list = $this->custom()->find($listId) ?? throw ActivityException::listNotFound();

        if ($list['profile_id'] !== $profileId && ! in_array($actor->userId, $this->custom()->shares($listId), true)) {
            throw ActivityException::listNotFound();
        }

        return $list;
    }

    /** @throws ActivityException */
    private function owned(int $profileId, int $listId): void
    {
        if (($this->custom()->find($listId)['profile_id'] ?? null) !== $profileId) {
            throw ActivityException::listNotFound();
        }
    }

    /** @throws ActivityException */
    private function name(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($name, 'UTF-8')));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            throw ActivityException::listName();
        }

        return $name;
    }

    private function custom(): CustomListRepository
    {
        return $this->custom ?? throw new \LogicException('The list service was built without its custom lists.');
    }
}
