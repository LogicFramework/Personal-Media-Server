<?php

declare(strict_types=1);

namespace Modules\Library\Controllers;

use Closure;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\LibraryException;

/**
 * The libraries of the signed-in account (LIB-11 to LIB-13). Every decision
 * about who may do what is taken by LibraryAccess.
 */
class LibraryController extends WebController
{
    public function index(): string
    {
        $actor  = $this->actor();
        $access = service('libraryAccess');
        $groups = ['own' => [], 'shared' => [], 'server' => []];

        foreach ($access->visible($actor) as $library) {
            $groups[$access->groupOf($actor, $library)][] = $library;
        }

        return view('Modules\Library\Views\libraries\index', [
            'title'     => lang('Library.web.title'),
            'nav'       => 'libraries',
            'groups'    => $groups,
            'canCreate' => $access->canCreate($actor),
            'isAdmin'   => $actor->isAdmin,
            'canManageAny' => $actor->isAdmin || $access->canCreate($actor),
            'owners'    => $this->usernames(),
        ]);
    }

    public function new(): ResponseInterface|string
    {
        $actor = $this->actor();

        if (! service('libraryAccess')->canCreate($actor)) {
            return $this->refused(new LibraryException('notGranted'));
        }

        return $this->picker('Modules\Library\Views\libraries\new', '/libraries/new', $actor->isAdmin ? null : $actor->userId, [
            'title' => lang('Library.web.create'),
            'nav'   => 'libraries',
            'kinds' => [LibraryKind::Mixed, LibraryKind::Movies, LibraryKind::Shows],
        ]);
    }

    public function create(): ResponseInterface
    {
        $back = '/libraries/new?' . http_build_query(['root' => $this->field('root'), 'path' => $this->field('path')]);
        $kind = LibraryKind::tryFrom($this->field('kind'));

        try {
            if ($kind === null) {
                throw new LibraryException('kind');
            }

            ['library' => $library, 'scanning' => $scanning] = service('libraryAccess')->createAndScan(
                $this->actor(),
                $this->field('name'),
                $kind,
                $this->interval(),
                $this->field('root'),
                $this->field('path'),
            );
        } catch (LibraryException $e) {
            return $this->failed($back, $e->getMessage())->with('old_name', mb_substr($this->field('name'), 0, 100))->withCookies();
        }

        // Without a scan the library exists all the same; it can be scanned from its page.
        return $this->done('/libraries/' . $library->id, lang($scanning ? 'Library.web.createdScanning' : 'Library.web.created'));
    }

    public function show(int $id): ResponseInterface|string
    {
        $actor  = $this->actor();
        $access = service('libraryAccess');

        try {
            $library  = $access->view($actor, $id);
            $search   = $access::searchTerm($this->request->getGet('q'));
            $page     = $this->request->getGet('page');
            $page     = is_string($page) && ctype_digit($page) ? min(1_000_000, (int) $page) : 1;
            $overview = $access->overview($actor, $id, $search, $page);
            $manages  = $access->canManage($actor, $library);

            return view('Modules\Library\Views\libraries\show', [
                'title'         => $library->name,
                'nav'           => 'libraries',
                'library'       => $library,
                'overview'      => $overview,
                'search'        => $search,
                'kinds'         => [LibraryKind::Mixed, LibraryKind::Movies, LibraryKind::Shows],
                'manages'       => $manages,
                'isAdmin'       => $actor->isAdmin,
                'owners'        => $this->usernames(),
                'accounts'      => $manages ? service('librarySharing')->shareCandidates($actor, $library) : [],
                'sharedWith'    => $manages ? service('librarySharing')->sharedWith($actor, $id) : [],
                'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
            ]);
        } catch (LibraryException $e) {
            return $this->refused($e);
        }
    }

    public function update(int $id): ResponseInterface
    {
        return $this->change($id, false, function () use ($id): string {
            service('libraryAccess')->update(
                $this->actor(),
                $id,
                $this->field('name'),
                $this->interval(),
                $this->field('enabled') === '1',
            );

            return lang('Library.web.saved');
        });
    }

    public function scan(int $id): ResponseInterface
    {
        return $this->change($id, false, function () use ($id): string {
            $chosen = $this->request->getPost('accept_empty');
            $chosen = is_array($chosen) ? array_filter($chosen, static fn ($value): bool => is_string($value) && ctype_digit($value)) : [];
            $queued = service('libraryAccess')->scan($this->actor(), $id, array_values(array_map(intval(...), $chosen)));

            if ($queued) {
                return lang('Library.web.scanQueued');
            }

            return lang($chosen === [] ? 'Library.web.scanAlready' : 'Library.web.scanAlreadyUnconfirmed');
        });
    }

    public function scanAll(): ResponseInterface
    {
        $result = service('libraryAccess')->scanAll($this->actor());

        // The page the button was pressed on, when it is a path of this site; anything else goes to the libraries.
        $return = $this->field('return');
        $to     = preg_match('#^/(?!/)[A-Za-z0-9._~/-]*$#D', $return) === 1 ? $return : '/libraries';

        $message = lang('Library.web.scanAllNone');

        if ($result['managed'] > 0) {
            $waiting = $result['managed'] - $result['queued'] - count($result['skipped']);
            $message = lang('Library.web.scanAllQueued', [$result['queued'], $result['managed']]);
            $message .= $waiting > 0 ? ' ' . lang('Library.web.scanAllWaiting', [$waiting]) : '';
            $message .= $result['skipped'] !== []
                ? ' ' . lang('Library.web.scanAllSkipped', [implode(', ', $result['skipped'])])
                : '';
        }

        return $this->done($to, $message);
    }

    public function kind(int $id): ResponseInterface
    {
        return $this->change($id, false, function () use ($id): string {
            $kind    = LibraryKind::tryFrom($this->field('kind')) ?? throw new LibraryException('kind');
            $changed = service('libraryAccess')->changeKind($this->actor(), $id, $kind);

            return lang($changed ? 'Library.web.kindChanged' : 'Library.web.kindUnchanged');
        });
    }

    public function newFolder(int $id): ResponseInterface|string
    {
        $access = service('libraryAccess');

        try {
            $library = $access->manage($this->actor(), $id);
        } catch (LibraryException $e) {
            return $this->refused($e);
        }

        return $this->picker('Modules\Library\Views\libraries\folder', "/libraries/{$id}/folders/new", service('folderAccess')->restrictedOwner($library), [
            'title'   => lang('Library.web.addFolder'),
            'library' => $library,
        ]);
    }

    public function addFolder(int $id): ResponseInterface
    {
        return $this->change($id, false, function () use ($id): string {
            ['scanning' => $scanning] = service('libraryAccess')->addFolderAndScan($this->actor(), $id, $this->field('root'), $this->field('path'));

            return lang($scanning ? 'Library.web.folderAddedScanning' : 'Library.web.folderAdded');
        });
    }

    public function removeFolder(int $id, int $folderId): ResponseInterface
    {
        $deleteEntries = $this->field('delete_entries') === '1';

        return $this->change($id, $deleteEntries, function () use ($id, $folderId, $deleteEntries): string {
            service('libraryAccess')->removeFolder($this->actor(), $id, $folderId, $deleteEntries);

            return lang('Library.web.folderRemoved');
        });
    }

    public function share(int $id): ResponseInterface
    {
        return $this->change($id, true, function () use ($id): string {
            $chosen = $this->request->getPost('accounts');
            $chosen = is_array($chosen) ? array_filter($chosen, static fn ($value): bool => is_string($value) && ctype_digit($value)) : [];

            service('librarySharing')->share($this->actor(), $id, $this->field('everyone') === '1', array_values(array_map(intval(...), $chosen)));

            return lang('Library.web.sharingSaved');
        });
    }

    public function purgeMissing(int $id): ResponseInterface
    {
        return $this->change($id, true, fn (): string => lang('Library.web.purged', [service('libraryAccess')->purgeMissing($this->actor(), $id)]));
    }

    public function delete(int $id): ResponseInterface
    {
        return $this->change($id, true, function () use ($id): string {
            service('libraryAccess')->delete($this->actor(), $id);

            return lang('Library.web.deleted');
        }, '/libraries');
    }

    /**
     * Runs a change to one library: first whether the account may make it, then
     * the password if the action asks for it, then the action.
     *
     * @param Closure(): string $action returns the message to show
     * @param string|null       $then   where to go after success, instead of the library
     */
    private function change(int $id, bool $confirm, Closure $action, ?string $then = null): ResponseInterface
    {
        $back = '/libraries/' . $id;

        try {
            service('libraryAccess')->manage($this->actor(), $id);

            if ($confirm && ($refusal = $this->unconfirmed()) !== null) {
                return $this->failed($back, $refusal)->withCookies();
            }

            $message = $action();
        } catch (LibraryException $e) {
            if ($e->errorCode === 'forbidden' || str_starts_with($e->errorCode, 'unknown')) {
                return $this->refused($e);
            }

            return $this->failed($back, $e->getMessage())->withCookies();
        }

        return $this->done($then ?? $back, $message);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function picker(string $view, string $address, ?int $restrictedTo, array $data): ResponseInterface|string
    {
        $query = $this->folderQuery();

        try {
            $picker = service('folderAccess')->picker($restrictedTo, $query['root'], $query['path']);
        } catch (LibraryException $e) {
            return $this->failed($address, $e->getMessage());
        }

        return view($view, $data + $picker + ['address' => $address]);
    }

    /**
     * @return int|null minutes; null for manual scans only
     *
     * @throws LibraryException
     */
    private function interval(): ?int
    {
        $value = trim($this->field('interval'));

        if ($value === '') {
            return null;
        }

        return ctype_digit($value) && strlen($value) <= 7 ? (int) $value : throw new LibraryException('interval');
    }

    /**
     * @return array<int, string>
     */
    private function usernames(): array
    {
        return array_column(service('accounts')->all(), 'username', 'id');
    }
}
