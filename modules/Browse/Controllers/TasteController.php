<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use App\Controllers\ReadsInput;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Activity\Services\TitleMark;
use Modules\Browse\Services\TitlePages;

/**
 * Like and dislike of a movie, a show or a person, by the profile selected in the session.
 * Only what the account may see; the mark is kept by TMDB's id.
 */
class TasteController extends BrowseController
{
    use ReadsInput;

    public function title(string $id): RedirectResponse
    {
        $title = service('catalog')->find($this->actor(), $this->id($id));

        if ($title === null || ! TitlePages::markable($title)) {
            throw PageNotFoundException::forPageNotFound();
        }

        service('tasteMarks')->markTitle($this->profile()->id, $title->kind->value, (int) $title->tmdbId, $this->mark());

        return redirect()->to('/titles/' . $title->id . '#actions');
    }

    public function person(string $id): RedirectResponse
    {
        $personId = $this->id($id);
        $page     = service('personPages')->of($this->actor(), $this->profile()->id, $personId, service('language')->getLocale());

        if ($page === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        service('tasteMarks')->markPerson($this->profile()->id, $page['tmdbId'], $this->mark());

        return redirect()->to('/people/' . $personId);
    }

    /** "like", "dislike", or "none" to clear; anything else is not one of ours. */
    private function mark(): ?TitleMark
    {
        return match ($this->field('value')) {
            'like'    => TitleMark::Like,
            'dislike' => TitleMark::Dislike,
            'none'    => null,
            default   => throw PageNotFoundException::forPageNotFound(),
        };
    }
}
