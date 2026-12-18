<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Closure;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\JobQueue;
use Modules\Library\Jobs\ScanLibraryJob;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Repositories\AccessRepository;
use Modules\Library\Repositories\LibraryRepository;
use Modules\Library\Repositories\MediaFileRepository;
use Modules\Library\Support\MediaRoots;
use Modules\Library\Support\ResolvedFolder;
use Modules\Library\Support\RootProblem;

/**
 * What a signed-in account may do with libraries. Every request from the web
 * goes through here; LibraryService itself trusts its caller.
 *
 * An account sees its own libraries and those shared with it; only the owner
 * and administrators change one. The library of an account that is not an
 * administrator holds only folders inside those granted to that account.
 */
class LibraryAccess
{
    /** Most sub-folders offered at once by the folder picker. */
    public const BROWSE_LIMIT = 500;

    /** File names shown on one page of a library. */
    public const LISTING_LIMIT = 100;

    /** Longest folder path looked up, in bytes: what Linux accepts as one path. */
    private const MAX_PATH = 4096;

    public function __construct(
        private readonly LibraryService $service,
        private readonly LibraryRepository $libraries,
        private readonly MediaFileRepository $files,
        private readonly AccessRepository $access,
        private readonly MediaRoots $roots,
        private readonly AccountService $accounts,
        private readonly AuditLog $audit,
        private readonly JobQueue $queue,
    ) {
    }

    /**
     * @return list<Library>
     */
    public function visible(Actor $actor): array
    {
        return $actor->isAdmin ? $this->libraries->all() : $this->access->visibleTo($actor->userId);
    }

    /**
     * Single movies, series and collections the account was given on top of whole libraries.
     * Administrators see everything and have none.
     *
     * @return list<array{scope: string, id: int}>
     */
    public function titleScopes(Actor $actor): array
    {
        return $actor->isAdmin ? [] : $this->access->titleScopes($actor->userId);
    }

    /**
     * @throws LibraryException "unknownLibrary" also for one the account may not see
     */
    public function view(Actor $actor, int $libraryId): Library
    {
        foreach ($this->visible($actor) as $library) {
            if ($library->id === $libraryId) {
                return $library;
            }
        }

        throw new LibraryException('unknownLibrary');
    }

    public function canManage(Actor $actor, Library $library): bool
    {
        return $actor->isAdmin || $library->ownerUserId === $actor->userId;
    }

    /**
     * @throws LibraryException
     */
    public function manage(Actor $actor, int $libraryId): Library
    {
        $library = $this->view($actor, $libraryId);

        return $this->canManage($actor, $library) ? $library : throw new LibraryException('forbidden');
    }

    public function canCreate(Actor $actor): bool
    {
        return $actor->isAdmin || $this->access->grants($actor->userId) !== [];
    }

    /**
     * A new library of the acting account, with its first folder, or nothing.
     *
     * @throws LibraryException
     */
    public function create(Actor $actor, string $name, LibraryKind $kind, ?int $interval, string $rootKey, string $path): Library
    {
        $folder = $this->allowedFolder($actor->isAdmin ? null : $actor->userId, $rootKey, $path);

        $library = $this->libraries->transaction(function () use ($actor, $name, $kind, $interval, $folder): Library {
            $library = $this->service->create($name, $kind, $interval, $actor->userId);
            $this->service->addFolder($library->id, $folder->rootKey, $folder->relativePath);

            return $library;
        });

        $this->record('library.created', $actor, ['library_id' => $library->id]);

        return $library;
    }

    /**
     * A new library, with its first scan asked for.
     *
     * @return array{library: Library, scanning: bool} scanning is false when the scan was
     *                                                 refused; the library exists anyway
     *
     * @throws LibraryException when no library was created
     */
    public function createAndScan(Actor $actor, string $name, LibraryKind $kind, ?int $interval, string $rootKey, string $path): array
    {
        $library = $this->create($actor, $name, $kind, $interval, $rootKey, $path);

        try {
            $this->scan($actor, $library->id);
        } catch (LibraryException) {
            return ['library' => $library, 'scanning' => false];
        }

        return ['library' => $library, 'scanning' => true];
    }

    /**
     * A new folder, with a scan of the library asked for, so that its files show up without
     * pressing Scan.
     *
     * @return array{folder: LibraryFolder, scanning: bool} scanning is false when no scan was
     *                                                     queued (a disabled library); the folder
     *                                                     is added anyway
     *
     * @throws LibraryException when the folder was not added
     */
    public function addFolderAndScan(Actor $actor, int $libraryId, string $rootKey, string $path): array
    {
        $folder = $this->addFolder($actor, $libraryId, $rootKey, $path);

        try {
            $this->scan($actor, $libraryId);
        } catch (LibraryException) {
            return ['folder' => $folder, 'scanning' => false];
        }

        return ['folder' => $folder, 'scanning' => true];
    }

    /**
     * Where a visible library is listed for an account: "own", "shared" or, for
     * an administrator, "server".
     */
    public function groupOf(Actor $actor, Library $library): string
    {
        return match (true) {
            $library->ownerUserId === $actor->userId        => 'own',
            $library->ownerUserId === null && $actor->isAdmin => 'server',
            default                                           => 'shared',
        };
    }

    /**
     * @return list<array{id: int, username: string}> everyone but the owner and administrators,
     *                                                who see everything anyway
     *
     * @throws LibraryException
     */
    public function shareCandidates(Actor $actor, Library $library): array
    {
        $library  = $this->manage($actor, $library->id);
        $accounts = array_filter(
            $this->accounts->all(),
            static fn (array $account): bool => ! $account['isAdmin'] && $account['id'] !== $library->ownerUserId,
        );

        return array_values(array_map(
            static fn (array $account): array => ['id' => $account['id'], 'username' => $account['username']],
            $accounts,
        ));
    }

    /**
     * @throws LibraryException
     */
    public function update(Actor $actor, int $libraryId, string $name, ?int $interval, bool $enabled): void
    {
        $library = $this->manage($actor, $libraryId);

        if ($enabled) {
            $this->assertFoldersGranted($library);
        }

        $this->service->update($libraryId, $name, $interval, $enabled);
    }

    /**
     * @throws LibraryException
     */
    public function addFolder(Actor $actor, int $libraryId, string $rootKey, string $path): LibraryFolder
    {
        $library = $this->manage($actor, $libraryId);
        $folder  = $this->allowedFolder($this->restrictedOwner($library), $rootKey, $path);

        $added = $this->service->addFolder($libraryId, $folder->rootKey, $folder->relativePath);
        $this->record('library.folder_added', $actor, ['library_id' => $libraryId, 'folder' => $added->label()]);

        return $added;
    }

    /**
     * @param bool $deleteEntries see LibraryService::removeFolder()
     *
     * @throws LibraryException
     */
    public function removeFolder(Actor $actor, int $libraryId, int $folderId, bool $deleteEntries): void
    {
        $this->manage($actor, $libraryId);
        $folder = $this->libraries->findFolder($folderId);

        if ($folder === null || $folder->libraryId !== $libraryId) {
            throw new LibraryException('unknownFolder');
        }

        $this->service->removeFolder($folderId, $deleteEntries);
        $this->record('library.folder_removed', $actor, ['library_id' => $libraryId, 'folder' => $folder->label()]);
    }

    /**
     * @param list<int> $acceptEmpty folders confirmed to have been emptied on purpose
     *
     * @return bool false when a scan was already queued or running; the confirmation
     *              is then not recorded and has to be given again
     *
     * @throws LibraryException
     */
    public function scan(Actor $actor, int $libraryId, array $acceptEmpty = []): bool
    {
        $this->assertFoldersGranted($this->manage($actor, $libraryId));

        $queued = $this->service->requestScan($libraryId, acceptEmpty: $acceptEmpty)->created;

        if ($queued && $acceptEmpty !== []) {
            $this->record('library.empty_confirmed', $actor, ['library_id' => $libraryId, 'folders' => implode(',', $acceptEmpty)]);
        }

        return $queued;
    }

    /**
     * Asks for a scan of every enabled library the person manages (one already queued or running is left as it is).
     *
     * "skipped" names the libraries that could not be scanned (a folder no longer granted), so they are not taken for ones already waiting.
     *
     * @return array{queued: int, managed: int, skipped: list<string>}
     */
    public function scanAll(Actor $actor): array
    {
        $queued  = 0;
        $managed = 0;
        $skipped = [];

        foreach ($this->visible($actor) as $library) {
            if (! $library->enabled) {
                continue;
            }

            try {
                $this->manage($actor, (int) $library->id);
            } catch (LibraryException) {
                continue; // Not theirs to manage.
            }

            $managed++;

            try {
                if ($this->scan($actor, (int) $library->id)) {
                    $queued++;
                }
            } catch (LibraryException) {
                $skipped[] = $library->name; // A folder no longer granted: the others still go.
            }
        }

        return ['queued' => $queued, 'managed' => $managed, 'skipped' => $skipped];
    }

    /**
     * @return bool false when the library already is of this kind, and nothing was done
     *
     * @throws LibraryException
     */
    public function changeKind(Actor $actor, int $libraryId, LibraryKind $kind): bool
    {
        $library = $this->manage($actor, $libraryId);
        $this->assertFoldersGranted($library);

        if ($library->kind === $kind) {
            return false;
        }

        $this->service->changeKind($libraryId, $kind);
        $this->record('library.kind_changed', $actor, ['library_id' => $libraryId, 'kind' => $kind->value]);

        return true;
    }

    /**
     * @throws LibraryException
     */
    public function purgeMissing(Actor $actor, int $libraryId): int
    {
        $this->manage($actor, $libraryId);
        $count = $this->service->purgeMissing($libraryId);
        $this->record('library.purged', $actor, ['library_id' => $libraryId, 'entries' => $count]);

        return $count;
    }

    /**
     * Deletes the library and its catalog entries. Media files are not touched.
     *
     * @throws LibraryException
     */
    public function delete(Actor $actor, int $libraryId): void
    {
        $this->manage($actor, $libraryId);
        $this->service->delete($libraryId, deleteEntries: true);
        $this->record('library.deleted', $actor, ['library_id' => $libraryId]);
    }

    /**
     * @return list<int> ids of the accounts the library is shared with one by one
     *
     * @throws LibraryException
     */
    public function sharedWith(Actor $actor, int $libraryId): array
    {
        $this->manage($actor, $libraryId);

        return $this->access->sharedWith($libraryId);
    }

    /**
     * @param list<int> $userIds
     *
     * @throws LibraryException
     */
    public function share(Actor $actor, int $libraryId, bool $everyone, array $userIds): void
    {
        $library = $this->manage($actor, $libraryId);
        $userIds = array_values(array_unique(array_diff($userIds, [$library->ownerUserId])));

        if (array_diff($userIds, array_column($this->accounts->all(), 'id')) !== []) {
            throw new LibraryException('unknownAccount');
        }

        $this->libraries->transaction(function () use ($libraryId, $everyone, $userIds): void {
            $this->access->replaceSharing($libraryId, $everyone, $userIds);
        });
        $this->record('library.shared', $actor, ['library_id' => $libraryId, 'everyone' => $everyone, 'accounts' => implode(',', $userIds)]);
    }

    /**
     * @return list<FolderGrant> Of every account.
     *
     * @throws LibraryException
     */
    public function allGrants(Actor $actor): array
    {
        $this->assertAdmin($actor);

        return $this->access->grants();
    }

    /**
     * @throws LibraryException
     */
    public function grant(Actor $actor, int $userId, string $rootKey, string $path): void
    {
        $this->assertAdmin($actor);

        if (! in_array($userId, array_column($this->accounts->all(), 'id'), true)) {
            throw new LibraryException('unknownAccount');
        }

        $folder = $this->allowedFolder(null, $rootKey, $path);

        if (! $this->access->insertGrant($userId, $folder->rootKey, $folder->relativePath)) {
            throw new LibraryException('grantExists');
        }

        $this->record('folder.granted', $actor, ['account' => $userId, 'folder' => $folder->rootKey . ':' . $folder->relativePath]);
    }

    /**
     * Takes a folder away. Libraries of that account which are no longer covered
     * are disabled, which hides them from others and stops scans; nothing is deleted.
     *
     * @return int number of libraries disabled
     *
     * @throws LibraryException
     */
    public function revoke(Actor $actor, int $grantId): int
    {
        $this->assertAdmin($actor);
        $grant = $this->access->findGrant($grantId) ?? throw new LibraryException('unknownGrant');

        $disabled = $this->libraries->transaction(function () use ($grant): int {
            $this->access->deleteGrant($grant->id);

            return $this->disableWithoutFolders($grant->userId);
        });

        // A stored path may not be text, which the log cannot hold.
        $folder = mb_scrub($grant->label(), 'UTF-8');
        $this->record('folder.revoked', $actor, ['account' => $grant->userId, 'folder' => $folder, 'disabled' => $disabled]);

        return $disabled;
    }

    /**
     * Disables the libraries of an account that hold folders not given to it,
     * for example after it stopped being an administrator.
     *
     * @return int number of libraries disabled
     *
     * @throws LibraryException
     */
    public function disableUngranted(Actor $actor, int $userId): int
    {
        $this->assertAdmin($actor);

        $disabled = $this->libraries->transaction(fn (): int => $this->disableWithoutFolders($userId));

        if ($disabled > 0) {
            $this->record('library.disabled', $actor, ['account' => $userId, 'disabled' => $disabled]);
        }

        return $disabled;
    }

    /**
     * What the page of one library shows.
     *
     * @param string $search part of a file's path, "" for every file; see searchTerm()
     * @param int    $page   from 1; brought into the pages there are
     *
     * @return array{counts: array<string, int>, files: list<array<string, mixed>>, matching: int, page: int, pages: int, folders: list<LibraryFolder>, lastRun: array<string, mixed>|null, scanning: bool}
     *
     * @throws LibraryException
     */
    public function overview(Actor $actor, int $libraryId, string $search = '', int $page = 1): array
    {
        $library = $this->view($actor, $libraryId);

        $matching = $this->files->countListed($libraryId, $search);
        $pages    = max(1, (int) ceil($matching / self::LISTING_LIMIT));
        $page     = max(1, min($pages, $page));

        return [
            'counts'   => $this->files->statusCounts($libraryId),
            'files'    => array_map(
                // Playable: on disk, read by a scan, and in a library that is enabled.
                static fn (array $file): array => $file + [
                    'playable' => $library->enabled && $file['status'] === 'present' && (int) $file['is_read'] === 1,
                ],
                $this->files->listing($libraryId, self::LISTING_LIMIT, ($page - 1) * self::LISTING_LIMIT, $search),
            ),
            'matching' => $matching,
            'page'     => $page,
            'pages'    => $pages,
            'folders'  => $this->libraries->folders($libraryId),
            'lastRun'  => $this->libraries->runs($libraryId, 1)[0] ?? null,
            'scanning' => $this->queue->isActive(ScanLibraryJob::TYPE . ':' . $libraryId),
        ];
    }

    /** What a request asks to filter the files by, as overview() takes it. */
    public static function searchTerm(mixed $value): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim(mb_substr($value, 0, 100)) : '';
    }

    /** Whether pms.mediaRoots names at least one usable entry. */
    public function hasMediaRoots(): bool
    {
        return $this->roots->keys() !== [];
    }

    /**
     * Where the folder picker starts: the granted folders of an account, or
     * every media root when it is not restricted.
     *
     * @return list<array{root: string, path: string}>
     */
    public function startingPoints(?int $restrictedTo): array
    {
        if ($restrictedTo === null) {
            return array_map(static fn (string $key): array => ['root' => $key, 'path' => ''], $this->roots->keys());
        }

        // A stored path that is not text can neither be opened nor sent to anyone.
        $grants = array_filter(
            $this->access->grants($restrictedTo),
            static fn (FolderGrant $g): bool => mb_check_encoding($g->relativePath, 'UTF-8'),
        );

        return array_values(array_map(
            static fn (FolderGrant $g): array => ['root' => $g->rootKey, 'path' => $g->relativePath],
            $grants,
        ));
    }

    /**
     * What the folder picker shows. With an empty root and exactly one place to
     * start, that one is opened, and `folder` is null if it cannot be.
     *
     * @param int|null $restrictedTo the account whose grants limit the folders
     *
     * @return array{starts: list<array{root: string, path: string}>, folder: array{root: string, path: string, parent: string|null, children: list<string>}|null, hasRoots: bool}
     *
     * @throws LibraryException when the folder asked for by name is refused
     */
    public function picker(?int $restrictedTo, string $rootKey, string $path): array
    {
        $starts = $this->startingPoints($restrictedTo);
        $folder = null;

        // With one place to start there is nothing to choose.
        $opened = $rootKey === '' && count($starts) === 1;

        if ($opened) {
            ['root' => $rootKey, 'path' => $path] = $starts[0];
        }

        if ($rootKey !== '') {
            try {
                $folder = $this->browse($restrictedTo, $rootKey, $path);
            } catch (LibraryException $e) {
                if (! $opened) {
                    throw $e;
                }
            }
        }

        return ['starts' => $starts, 'folder' => $folder, 'hasRoots' => $this->hasMediaRoots()];
    }

    /**
     * The sub-folders of a folder the picker may show. Only lists directories.
     *
     * @return array{root: string, path: string, parent: string|null, children: list<string>}
     *
     * @throws LibraryException
     */
    public function browse(?int $restrictedTo, string $rootKey, string $path): array
    {
        $folder  = $this->allowedFolder($restrictedTo, $rootKey, $path);
        $entries = @is_readable($folder->path) ? @scandir($folder->path) : false;

        if ($entries === false) {
            throw new LibraryException($folder->relativePath === '' ? RootProblem::Unreadable->value : 'folderUnreadable');
        }

        $children = [];

        foreach ($entries as $name) {
            if (str_starts_with($name, '.') || ! mb_check_encoding($name, 'UTF-8')) {
                continue;
            }

            $child = ltrim($folder->relativePath . '/' . $name, '/');

            // A link may lead elsewhere: offer it only if what it leads to is allowed too.
            if ($this->isAllowed($restrictedTo, $folder->rootKey, $child)) {
                $children[] = $child;

                if (count($children) >= self::BROWSE_LIMIT) {
                    break;
                }
            }
        }

        $parent = null;

        if ($folder->relativePath !== '') {
            $above  = str_contains($folder->relativePath, '/') ? dirname($folder->relativePath) : '';
            $parent = $this->isAllowed($restrictedTo, $folder->rootKey, $above) ? $above : null;
        }

        return ['root' => $folder->rootKey, 'path' => $folder->relativePath, 'parent' => $parent, 'children' => $children];
    }

    /**
     * The account whose grants limit the folders of a library; null when none do
     * (a server library, or one owned by an administrator).
     */
    public function restrictedOwner(Library $library): ?int
    {
        return $library->ownerUserId === null || $this->accounts->isAdmin($library->ownerUserId) ? null : $library->ownerUserId;
    }

    /**
     * A folder of a library may be used only while the owner whose grants limit
     * it still has it, both as stored and as it resolves now. An unavailable
     * disk is not a lost permission.
     *
     * @throws LibraryException "notGranted"
     */
    public function assertFolderGranted(Library $library, string $rootKey, string $relativePath): void
    {
        $owner = $this->restrictedOwner($library);

        if ($owner === null) {
            return;
        }

        $grants  = $this->access->grants($owner);
        $covered = static fn (string $key, string $relative): bool => array_filter(
            $grants,
            static fn (FolderGrant $g): bool => $g->covers($key, $relative),
        ) !== [];
        $resolved = $this->roots->resolveFolder($rootKey, $relativePath);

        if (! $covered($rootKey, $relativePath) || ($resolved !== null && ! $covered($resolved->rootKey, $resolved->relativePath))) {
            throw new LibraryException('notGranted');
        }
    }

    private function isAllowed(?int $restrictedTo, string $rootKey, string $path): bool
    {
        try {
            $this->allowedFolder($restrictedTo, $rootKey, $path);

            return true;
        } catch (LibraryException) {
            return false;
        }
    }

    /**
     * A real folder below a media root that the restriction allows. Links are
     * resolved before the comparison, so one cannot lead out of a granted folder.
     *
     * @throws LibraryException
     */
    private function allowedFolder(?int $restrictedTo, string $rootKey, string $path): ResolvedFolder
    {
        // Before anything is read: every part of a path is looked up on disk.
        if (strlen($path) > self::MAX_PATH) {
            throw new LibraryException('folder');
        }

        if ($restrictedTo === null) {
            return $this->resolve($rootKey, $path);
        }

        $grants  = $this->access->grants($restrictedTo);
        $covered = static fn (string $key, string $relative): bool => array_filter(
            $grants,
            static fn (FolderGrant $g): bool => $g->covers($key, $relative),
        ) !== [];

        try {
            $folder = $this->resolve($rootKey, $path);
        } catch (LibraryException $e) {
            // Outside the granted folders, do not even say whether something exists.
            $asked    = trim($path, '/');
            $segments = explode('/', $asked);
            $within   = $covered($rootKey, $asked) && ! in_array('..', $segments, true)
                && ! $this->leaves($rootKey, $segments, $covered);

            throw $within ? $e : new LibraryException('notGranted');
        }

        return $covered($folder->rootKey, $folder->relativePath) ? $folder : throw new LibraryException('notGranted');
    }

    /**
     * Whether a link on the way to a folder does not provably stay in the
     * granted folders. What lies behind such a link may not be told apart.
     *
     * @param list<string>                  $segments of the path asked for
     * @param Closure(string, string): bool $covered
     */
    private function leaves(string $rootKey, array $segments, Closure $covered): bool
    {
        $prefix = '';

        foreach ($segments as $segment) {
            $prefix = ltrim($prefix . '/' . $segment, '/');
            $path   = $this->roots->configuredPath($rootKey, $prefix);

            if ($path === null) {
                break;
            }

            // Suppressed: outside open_basedir these warn, which would end the request.
            if (! @is_link($path)) {
                // Nothing lies below what does not exist.
                if (! @file_exists($path)) {
                    break;
                }

                continue;
            }

            $target = $this->roots->resolveFolder($rootKey, $prefix);

            if ($target === null || ! $covered($target->rootKey, $target->relativePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws LibraryException
     */
    private function resolve(string $rootKey, string $path): ResolvedFolder
    {
        $folder = $this->roots->resolveFolder($rootKey, trim($path, '/'))
            ?? throw new LibraryException($this->roots->rootProblem($rootKey)->value ?? 'folder');

        // A name that is not text cannot be stored or sent to anyone.
        return mb_check_encoding($folder->relativePath, 'UTF-8') ? $folder : throw new LibraryException('folder');
    }

    private function disableWithoutFolders(int $userId): int
    {
        $disabled = 0;

        foreach ($this->libraries->all() as $library) {
            if ($library->ownerUserId === $userId && $library->enabled && ! $this->foldersGranted($library)) {
                $this->libraries->update($library->id, $library->name, $library->scanIntervalMinutes, false);
                $disabled++;
            }
        }

        return $disabled;
    }

    private function foldersGranted(Library $library): bool
    {
        $owner = $this->restrictedOwner($library);

        if ($owner === null) {
            return true;
        }

        $grants = $this->access->grants($owner);

        foreach ($this->libraries->folders($library->id) as $folder) {
            if (array_filter($grants, static fn (FolderGrant $g): bool => $g->covers($folder->rootKey, $folder->relativePath)) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws LibraryException
     */
    private function assertFoldersGranted(Library $library): void
    {
        if (! $this->foldersGranted($library)) {
            throw new LibraryException('notGranted');
        }
    }

    /**
     * @throws LibraryException
     */
    private function assertAdmin(Actor $actor): void
    {
        if (! $actor->isAdmin) {
            throw new LibraryException('forbidden');
        }
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function record(string $event, Actor $actor, array $context): void
    {
        $this->audit->record($event, $actor->userId, address: is_cli() ? null : service('request')->getIPAddress(), context: $context);
    }
}
