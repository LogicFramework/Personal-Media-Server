<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use CodeIgniter\I18n\Time;
use Modules\Activity\Repositories\ListRepository;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\TitleContext;
use Modules\Library\Services\Actor;

/**
 * Favorites and watchlist of one profile (ACT-02): movies and shows of
 * libraries the account may see. What it may no longer see stays stored and is
 * left out.
 */
class ListService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ListRepository $lists,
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
}
