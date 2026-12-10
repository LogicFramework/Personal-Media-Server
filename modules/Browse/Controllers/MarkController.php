<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Activity\Services\ActivityException;
use Modules\Identity\Controllers\ReadsInput;

/**
 * The buttons of the pages: watched state by hand (ACT-06) and taking a title off
 * "Continue watching". Always of the profile selected in the session.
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

    public function removeFromContinue(string $id): RedirectResponse
    {
        try {
            service('watchProgress')->removeFromContinue($this->actor(), $this->profile()->id, $this->id($id));
        } catch (ActivityException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return redirect()->to('/')->with('message', lang('Browse.home.removed'));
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
