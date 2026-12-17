<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Activity\Services\ActivityException;
use Modules\Browse\Services\ListFilters;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Controllers\ReadsInput;

/**
 * The buttons of the pages: watched state by hand (ACT-06), also from a "Continue and next up" card.
 * Always of the profile selected in the session.
 */
class MarkController extends BrowseController
{
    use ReadsInput;

    /** More than a page of a list holds; a longer request is not one of ours. */
    private const MOST_AT_ONCE = 200;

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

    public function movies(): RedirectResponse
    {
        return $this->markMany(TitleKind::Movie, 'movies');
    }

    public function shows(): RedirectResponse
    {
        return $this->markMany(TitleKind::Show, 'shows');
    }

    /**
     * The button of a "Continue and next up" card: the movie, or the whole show, becomes
     * unwatched. The history stays.
     */
    public function unwatched(string $id): RedirectResponse
    {
        try {
            service('watchProgress')->clearWatched($this->actor(), $this->profile()->id, $this->id($id));
        } catch (ActivityException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return redirect()->to('/')->with('message', lang('Browse.home.markedUnwatched'));
    }

    /**
     * The ticked titles of a list. One that the account cannot see, or of the
     * other kind, is left alone.
     */
    private function markMany(TitleKind $kind, string $path): RedirectResponse
    {
        $value = $this->field('value');
        $ids   = $this->request->getPost('ids');
        $ids   = is_array($ids) ? array_values(array_unique(array_filter(
            $ids,
            static fn (mixed $id): bool => is_string($id) && preg_match('/^[1-9]\d{0,17}$/D', $id) === 1,
        ))) : [];

        if (($value !== '0' && $value !== '1') || count($ids) > self::MOST_AT_ONCE) {
            throw PageNotFoundException::forPageNotFound();
        }

        // Back to the same list, built from known parameters only.
        $filters = ListFilters::fromQuery($this->filters());
        $query   = ['select' => '1'] + $filters->query() + array_filter(['page' => $this->query('page')], static fn (string $page): bool => preg_match('/^[1-9]\d{0,5}$/D', $page) === 1);
        $back    = redirect()->to('/' . $path . '?' . http_build_query($query));
        $found   = $ids === [] ? [] : service('catalog')->contexts($this->actor(), array_map(intval(...), $ids));
        $done    = 0;

        foreach ($found as $titleId => $context) {
            if ($context->title->kind !== $kind) {
                continue;
            }

            $progress = service('watchProgress');

            try {
                if ($value === '1') {
                    $progress->markWatched($this->actor(), $this->profile()->id, $titleId);
                } else {
                    $progress->clearWatched($this->actor(), $this->profile()->id, $titleId);
                }
            } catch (ActivityException) {
                continue;
            }

            $done++;
        }

        return $back->with('message', $done === 0
            ? lang('Browse.select.none')
            : lang('Browse.select.' . ($value === '1' ? 'markedWatched' : 'markedUnwatched'), [$done]));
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
        $anchor = $context->title->id === $context->top->id ? '#actions' : '';

        return redirect()->to(TitleController::address($context->top, $context->title) . $anchor);
    }
}
