<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use Closure;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Activity\Services\ActivityException;
use Modules\Catalog\Services\TitleContext;
use Modules\Identity\Controllers\ReadsInput;

/**
 * /lists: the lists a person names themselves, and those shared with them. Who may read or change
 * one is decided by ListService.
 */
class CustomListController extends BrowseController
{
    use ReadsInput;

    public function index(): string
    {
        return view('Modules\Browse\Views\lists', [
            'title' => lang('Browse.lists.title'),
            'nav'   => 'lists',
            'lists' => service('profileLists')->customLists($this->actor(), $this->profile()->id),
        ]);
    }

    public function create(): RedirectResponse
    {
        try {
            $id = service('profileLists')->createList($this->profile()->id, $this->field('name'));
        } catch (ActivityException $e) {
            return redirect()->to('/lists')->with('error', $e->getMessage());
        }

        $title = $this->field('title_id');

        // Made from a title page: the title goes on it at once.
        if (preg_match('/^[1-9]\d{0,17}$/D', $title) === 1) {
            return $this->change($id, fn () => service('profileLists')->addToList($this->actor(), $this->profile()->id, $id, (int) $title), lang('Browse.lists.added'));
        }

        return redirect()->to('/lists/' . $id)->with('message', lang('Browse.lists.created'));
    }

    public function show(string $id): string
    {
        $actor = $this->actor();

        try {
            $list = service('profileLists')->customList($actor, $this->profile()->id, $this->id($id));
        } catch (ActivityException) {
            throw PageNotFoundException::forPageNotFound();
        }

        $accounts = $list['mine'] ? array_values(array_filter(
            service('accounts')->all(),
            static fn (array $account): bool => $account['id'] !== $actor->userId && ! $account['isDisabled'],
        )) : [];

        return view('Modules\Browse\Views\custom-list', [
            'title'    => $list['name'],
            'nav'      => 'lists',
            'list'     => $list,
            'cards'    => service('titleCards')->of($actor, $this->profile()->id, array_map(static fn (TitleContext $c) => $c->title, $list['entries'])),
            'accounts' => $accounts,
        ]);
    }

    public function rename(string $id): RedirectResponse
    {
        return $this->change($this->id($id), fn () => service('profileLists')->renameList($this->profile()->id, $this->id($id), $this->field('name')), lang('Browse.lists.renamed'));
    }

    public function delete(string $id): RedirectResponse
    {
        try {
            service('profileLists')->deleteList($this->profile()->id, $this->id($id));
        } catch (ActivityException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return redirect()->to('/lists')->with('message', lang('Browse.lists.deleted'));
    }

    public function share(string $id): RedirectResponse
    {
        $chosen = $this->request->getPost('accounts');
        $chosen = is_array($chosen) ? array_map('intval', array_filter($chosen, static fn (mixed $v): bool => is_string($v) && ctype_digit($v))) : [];

        return $this->change($this->id($id), fn () => service('profileLists')->shareList($this->profile()->id, $this->id($id), array_values($chosen), $this->actor()->userId), lang('Browse.lists.shared'));
    }

    public function add(string $id): RedirectResponse
    {
        return $this->change($this->id($id), fn () => service('profileLists')->addToList($this->actor(), $this->profile()->id, $this->id($id), $this->id($this->field('title_id'))), lang('Browse.lists.added'));
    }

    /** The form of a title page: the list is chosen in it. */
    public function addChosen(): RedirectResponse
    {
        return $this->add($this->field('list_id'));
    }

    public function remove(string $id, string $titleId): RedirectResponse
    {
        return $this->change($this->id($id), fn () => service('profileLists')->removeFromList($this->profile()->id, $this->id($id), $this->id($titleId)), lang('Browse.lists.removed'));
    }

    public function move(string $id, string $titleId): RedirectResponse
    {
        $step = $this->field('step') === '-1' ? -1 : 1;

        return $this->change($this->id($id), fn () => service('profileLists')->moveInList($this->actor(), $this->profile()->id, $this->id($id), $this->id($titleId), $step), '');
    }

    /**
     * Does a change and goes back where it was asked from: the title page for its buttons, the list
     * otherwise. A list that is not the person's is not there.
     *
     * @param Closure(): void $change
     */
    private function change(int $listId, Closure $change, string $message): RedirectResponse
    {
        try {
            $change();
        } catch (ActivityException $e) {
            if ($e->errorCode === 'listNotFound') {
                throw PageNotFoundException::forPageNotFound();
            }

            return redirect()->to($this->back($listId))->with('error', $e->getMessage());
        }

        $redirect = redirect()->to($this->back($listId));

        return $message === '' ? $redirect : $redirect->with('message', $message);
    }

    private function back(int $listId): string
    {
        $from = $this->field('from');

        return preg_match('#^/titles/[1-9]\d{0,17}$#D', $from) === 1 ? $from : '/lists/' . $listId;
    }
}
