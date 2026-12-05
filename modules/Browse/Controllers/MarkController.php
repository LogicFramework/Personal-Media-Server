<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Activity\Services\ActivityException;
use Modules\Activity\Services\ProfileList;
use Modules\Identity\Controllers\ReadsInput;

/**
 * The buttons of the pages: watched state by hand (ACT-06), favorites and
 * watchlist (ACT-02). Always of the profile selected in the session.
 */
class MarkController extends BrowseController
{
    use ReadsInput;

    public function watched(string $id): RedirectResponse
    {
        return $this->mark($id, function (int $titleId, bool $on): void {
            $progress = service('watchProgress');

            if ($on) {
                $progress->markWatched($this->actor(), $this->profile()->id, $titleId);
            } else {
                $progress->clearWatched($this->actor(), $this->profile()->id, $titleId);
            }
        });
    }

    public function favorite(string $id): RedirectResponse
    {
        return $this->listed($id, ProfileList::Favorites);
    }

    public function watchlist(string $id): RedirectResponse
    {
        return $this->listed($id, ProfileList::Watchlist);
    }

    private function listed(string $id, ProfileList $list): RedirectResponse
    {
        return $this->mark($id, function (int $titleId, bool $on) use ($list): void {
            service('profileLists')->set($this->actor(), $this->profile()->id, $list, $titleId, $on);
        });
    }

    /**
     * @param Closure(int, bool): void $work
     */
    private function mark(string $id, Closure $work): RedirectResponse
    {
        $value   = $this->field('value');
        $titleId = $this->id($id);
        $context = service('catalog')->contexts($this->actor(), [$titleId])[$titleId] ?? null;

        if ($context === null || ($value !== '0' && $value !== '1')) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $work($titleId, $value === '1');
        } catch (ActivityException) {
            throw PageNotFoundException::forPageNotFound();
        }

        // Back to where the button was; never an address the request names.
        $from = $this->field('from');

        if ($from === ProfileList::Favorites->value || $from === ProfileList::Watchlist->value) {
            return redirect()->to('/my-list?tab=' . $from);
        }

        $anchor = $context->title->id === $context->top->id ? '#actions' : '';

        return redirect()->to(TitleController::address($context->top, $context->title) . $anchor);
    }
}
